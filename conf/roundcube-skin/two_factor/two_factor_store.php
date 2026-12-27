<?php

/**
 * The secrets, recovery codes and remembered devices of the second login step.
 *
 * They are in a database of their own, not in Roundcube's, so that only PHP and root can
 * read them. Codes and device tokens are stored as hashes. Each check of a code runs in a
 * transaction that locks the database, so that many requests at once can't get more
 * attempts than the limit or use a code twice.
 *
 * tools/webmail-2fa.sh uses the same tables.
 */
class two_factor_store
{
    public const DEVICE_LIFETIME = 30 * 86400;
    public const RECOVERY_CODES = 10;

    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    private const FREE_FAILURES = 5;
    private const MAX_LOCK = 3600;

    private $db;

    public function __construct(string $file)
    {
        $umask = umask(0077);

        try {
            $this->db = new PDO('sqlite:' . $file, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT => 10,
            ]);
            $this->db->exec('CREATE TABLE IF NOT EXISTS accounts (
                email TEXT PRIMARY KEY,
                enrollment TEXT,
                secret TEXT,
                new_secret TEXT,
                last_step INTEGER NOT NULL DEFAULT 0,
                failures INTEGER NOT NULL DEFAULT 0,
                locked_until INTEGER NOT NULL DEFAULT 0
            )');
            $this->db->exec('CREATE TABLE IF NOT EXISTS recovery_codes (
                email TEXT NOT NULL, hash TEXT NOT NULL, PRIMARY KEY (email, hash)
            )');
            $this->db->exec('CREATE TABLE IF NOT EXISTS devices (
                hash TEXT PRIMARY KEY, email TEXT NOT NULL, expires INTEGER NOT NULL
            )');
        } finally {
            umask($umask);
        }
    }

    /**
     * Identifies the current activation, or null if the user has no second step.
     */
    public function enrollment(string $email): ?string
    {
        return $this->account($email)['enrollment'] ?? null;
    }

    public function new_secret(string $email): string
    {
        $secret = '';
        foreach (str_split(random_bytes(32)) as $byte) {
            $secret .= self::ALPHABET[ord($byte) & 31];
        }

        $this->query('INSERT INTO accounts (email, new_secret) VALUES (?, ?)
            ON CONFLICT (email) DO UPDATE SET new_secret = excluded.new_secret', [self::key($email), $secret]);

        return $secret;
    }

    public function pending_secret(string $email): ?string
    {
        return $this->account($email)['new_secret'] ?? null;
    }

    public function forget_new_secret(string $email): void
    {
        $this->query('UPDATE accounts SET new_secret = NULL WHERE email = ?', [self::key($email)]);
    }

    /**
     * Turns the second step on if the code fits the new secret. Returns the recovery codes.
     */
    public function enable(string $email, string $code): ?array
    {
        return $this->transaction(function () use ($email, $code) {
            $account = $this->account($email);

            if (empty($account['new_secret']) || !empty($account['enrollment'])
                || !($step = self::matching_step($account['new_secret'], self::clean($code), 0))
            ) {
                return null;
            }

            $this->query('UPDATE accounts SET enrollment = ?, secret = new_secret, new_secret = NULL,
                last_step = ?, failures = 0, locked_until = 0 WHERE email = ?',
                [bin2hex(random_bytes(16)), $step, self::key($email)]);
            $this->forget_devices($email);

            return $this->renew_recovery_codes($email);
        });
    }

    public function disable(string $email): void
    {
        foreach (['devices', 'recovery_codes', 'accounts'] as $table) {
            $this->query("DELETE FROM {$table} WHERE email = ?", [self::key($email)]);
        }
    }

    /**
     * Checks a code of the app or a recovery code. Both work only once.
     *
     * @return int 0 if the code is right, -1 if it's wrong, or the seconds until the next attempt
     */
    public function check(string $email, string $code): int
    {
        return $this->transaction(function () use ($email, $code) {
            $account = $this->account($email);
            $email = self::key($email);
            $now = time();

            if (empty($account['enrollment'])) {
                return -1;
            }

            if ($account['locked_until'] > $now) {
                return $account['locked_until'] - $now;
            }

            $code = self::clean($code);
            $step = self::matching_step($account['secret'], $code, (int) $account['last_step']);

            if ($step || $this->query('DELETE FROM recovery_codes WHERE email = ? AND hash = ?',
                [$email, hash('sha256', $code)])->rowCount()
            ) {
                $this->query('UPDATE accounts SET last_step = ?, failures = 0, locked_until = 0 WHERE email = ?',
                    [$step ?: $account['last_step'], $email]);

                return 0;
            }

            // Whoever gets here knows the password. After five wrong codes in a row, each
            // attempt doubles the wait, from a minute up to an hour.
            $failures = $account['failures'] + 1;
            $wait = $failures < self::FREE_FAILURES ? 0
                : min(self::MAX_LOCK, 60 * 2 ** min(10, $failures - self::FREE_FAILURES));
            $this->query('UPDATE accounts SET failures = ?, locked_until = ? WHERE email = ?',
                [$failures, $wait ? $now + $wait : 0, $email]);

            return $wait ?: -1;
        });
    }

    public function renew_recovery_codes(string $email): array
    {
        $email = self::key($email);
        $this->query('DELETE FROM recovery_codes WHERE email = ?', [$email]);

        $codes = [];
        while (count($codes) < self::RECOVERY_CODES) {
            $code = '';
            foreach (str_split(random_bytes(12)) as $byte) {
                $code .= self::ALPHABET[ord($byte) & 31];
            }
            $this->query('INSERT INTO recovery_codes (email, hash) VALUES (?, ?)', [$email, hash('sha256', $code)]);
            $codes[] = implode('-', str_split($code, 4));
        }

        return $codes;
    }

    public function count_recovery_codes(string $email): int
    {
        return (int) $this->query('SELECT COUNT(*) FROM recovery_codes WHERE email = ?', [self::key($email)])->fetchColumn();
    }

    public function add_device(string $email): string
    {
        $token = bin2hex(random_bytes(32));
        $this->query('DELETE FROM devices WHERE expires < ?', [time()]);
        $this->query('INSERT INTO devices (hash, email, expires) VALUES (?, ?, ?)',
            [hash('sha256', $token), self::key($email), time() + self::DEVICE_LIFETIME]);

        return $token;
    }

    /**
     * Whether the user has entered a code on this device. If so, its time starts again.
     */
    public function use_device(string $email, string $token): bool
    {
        return $this->query('UPDATE devices SET expires = ? WHERE hash = ? AND email = ? AND expires > ?',
            [time() + self::DEVICE_LIFETIME, hash('sha256', $token), self::key($email), time()])->rowCount() > 0;
    }

    public function forget_device(string $token): void
    {
        $this->query('DELETE FROM devices WHERE hash = ?', [hash('sha256', $token)]);
    }

    public function forget_devices(string $email): void
    {
        $this->query('DELETE FROM devices WHERE email = ?', [self::key($email)]);
    }

    public function count_devices(string $email): int
    {
        return (int) $this->query('SELECT COUNT(*) FROM devices WHERE email = ? AND expires > ?',
            [self::key($email), time()])->fetchColumn();
    }

    /**
     * The time step of a six-digit code (RFC 6238), or 0 if it's wrong or was used already.
     * The clock of the phone may be half a minute off.
     */
    public static function matching_step(string $secret, string $code, int $last_step): int
    {
        if (!preg_match('/^\d{6}$/D', $code)) {
            return 0;
        }

        $bits = '';
        foreach (str_split($secret) as $char) {
            $bits .= sprintf('%05b', strpos(self::ALPHABET, $char));
        }
        $key = '';
        foreach (str_split(substr($bits, 0, intdiv(strlen($bits), 8) * 8), 8) as $byte) {
            $key .= chr(bindec($byte));
        }

        $now = intdiv(time(), 30);
        for ($step = max($now - 1, $last_step + 1); $step <= $now + 1; $step++) {
            $hash = hash_hmac('sha1', pack('J', $step), $key, true);
            $number = unpack('N', $hash, ord($hash[19]) & 15)[1] & 0x7fffffff;
            if (hash_equals(sprintf('%06d', $number % 1000000), $code)) {
                return $step;
            }
        }

        return 0;
    }

    private static function clean(string $code): string
    {
        return strtoupper(preg_replace('/[^a-z0-9]/i', '', $code));
    }

    private static function key(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    private function account(string $email): ?array
    {
        return $this->query('SELECT * FROM accounts WHERE email = ?', [self::key($email)])->fetch() ?: null;
    }

    private function query(string $sql, array $params): PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);

        return $statement;
    }

    private function transaction(callable $callback)
    {
        $this->db->exec('BEGIN IMMEDIATE');

        try {
            $result = $callback();
            $this->db->exec('COMMIT');

            return $result;
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }
}
