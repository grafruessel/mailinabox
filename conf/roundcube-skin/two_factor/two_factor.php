<?php

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

require_once __DIR__ . '/two_factor_store.php';

/**
 * A second login step for users who turn it on in the settings: a code from an
 * authenticator app, or a recovery code.
 *
 * How it holds: after the password was right, the login is taken out of the session and put
 * aside until the code was entered. Until then Roundcube sees a visitor who isn't signed in,
 * whatever the browser asks for. In addition, a session that is signed in must carry the mark
 * of the user's current activation, or it ends. So sessions from before the activation end too.
 *
 * "Keep me logged in" (plugin persistent_login) replaces only the password. A device on which
 * the box is ticked also gets a token of ours after the code was entered, and isn't asked
 * again for 30 days after its last login. Without that token the code is needed, even if
 * persistent_login signs the user in. Signing out deletes the token.
 *
 * This must be the first plugin in the list, so that nothing runs before its check.
 */
class two_factor extends rcube_plugin
{
    private const COOKIE = 'roundcube_device';
    private const PENDING = 'two_factor_pending';
    private const PASSED = 'two_factor_passed';
    private const TIMEOUT = 600;

    // What stays in the session while the login is put aside
    private const KEEP = ['language', 'auth_secret', 'request_token', 'task'];

    private $rc;
    private $store;
    private $error;
    private $codes;

    public function init()
    {
        $this->rc = rcmail::get_instance();

        $this->add_hook('startup', [$this, 'startup']);
        $this->add_hook('logout_after', [$this, 'logout_after']);

        if ($this->rc->task == 'settings') {
            $this->add_texts('localization/');
            $this->add_hook('settings_actions', [$this, 'settings_actions']);
            $this->register_action('plugin.two_factor', [$this, 'settings_page']);
            $this->register_action('plugin.two_factor-save', [$this, 'settings_save']);
        }
    }

    /**
     * Runs before every request is handled.
     */
    public function startup($args)
    {
        // Added here to run after the same hook of all other plugins, which need the login
        $this->add_hook('login_after', [$this, 'login_after']);

        if (!empty($_SESSION['user_id'])) {
            $enrollment = $this->store()->enrollment($_SESSION['username']);

            if ($enrollment !== null && ($_SESSION[self::PASSED] ?? null) !== $enrollment) {
                $this->rc->kill_session();
                $this->back_to_login();
            }
        } elseif (!empty($_SESSION[self::PENDING])) {
            $this->second_step();
        }

        return $args;
    }

    /**
     * Runs after the password was right, also if persistent_login sent it.
     */
    public function login_after($args)
    {
        $user = $_SESSION['username'];
        $enrollment = $this->store()->enrollment($user);

        if ($enrollment === null) {
            return $args;
        }

        // On the login form the checkbox decides, else persistent_login has signed the user in
        $remember = !isset($_POST['_user']) || !empty($_POST['_ifpl']);
        $token = $this->device_token();

        if ($remember && $token !== '' && $this->store()->use_device($user, $token)) {
            $_SESSION[self::PASSED] = $enrollment;
            $this->set_device_cookie($token);

            return $args;
        }

        $this->forget_device();

        $login = array_diff_key($_SESSION, array_flip(self::KEEP));
        foreach (array_keys($login) as $name) {
            $this->rc->session->remove($name);
        }

        unset($args['abort'], $args['_err']);
        $_SESSION[self::PENDING] = [
            'login' => $login,
            'enrollment' => $enrollment,
            'remember' => $remember,
            'target' => $args,
            'expires' => time() + self::TIMEOUT,
        ];

        $this->rc->output->redirect(['_task' => 'login'], 0, true);
    }

    public function logout_after($args)
    {
        $this->forget_device();

        return $args;
    }

    /**
     * The page that asks for the code.
     */
    private function second_step()
    {
        $pending = $_SESSION[self::PENDING];
        $user = $pending['login']['username'];

        if ($pending['expires'] < time()
            || $pending['enrollment'] !== $this->store()->enrollment($user)
            || !$this->rc->session->check_auth()
        ) {
            $this->rc->kill_session();
            $this->back_to_login();

            return;
        }

        $this->add_texts('localization/');

        if ($this->rc->output->ajax_call || !empty($_REQUEST['_framed'])) {
            $this->back_to_login();
            exit;
        }

        if ($_SERVER['REQUEST_METHOD'] == 'POST') {
            if (!$this->rc->check_request()) {
                $this->error = $this->rc->gettext('invalidrequest');
            } elseif (isset($_POST['_cancel'])) {
                $this->rc->kill_session();
                // persistent_login has to forget this device, or it would come back here
                $this->rc->plugins->exec_hook('logout_after', ['user' => $user]);
                $this->rc->output->redirect(['_task' => 'login'], 0, true);
            } elseif ($this->check_code($user)) {
                $this->finish_login($pending, $user);
            }
        }

        $this->register_handler('plugin.two_factor_form', [$this, 'code_form']);
        $this->include_stylesheet($this->local_skin_path() . '/two_factor.css');
        $this->rc->output->set_pagetitle($this->gettext('title'));
        $this->rc->output->send('two_factor.code');
        exit;
    }

    private function finish_login($pending, $user)
    {
        // A new session, like Roundcube starts one after the password
        $keep = array_intersect_key($_SESSION, ['language' => 1]);
        $this->rc->session->kill();
        $_SESSION = $pending['login'] + $keep;
        $_SESSION[self::PASSED] = $pending['enrollment'];
        $_SESSION['login_time'] = time();
        $this->rc->session->regenerate_id(false);
        $this->rc->session->set_auth_cookie();

        if ($pending['remember']) {
            $this->set_device_cookie($this->store()->add_device($user));
        }

        $this->rc->output->redirect($pending['target'] + ['_task' => 'mail'], 0, true);
    }

    /**
     * Checks the code in the request. A wrong one is logged in a form that fail2ban counts,
     * see conf/fail2ban/filter.d/miab-roundcube.conf.
     */
    private function check_code($user)
    {
        $code = rcube_utils::get_input_string('_code', rcube_utils::INPUT_POST);
        $result = $this->store()->check($user, $code);

        if ($result === 0) {
            return true;
        }

        rcube::write_log('errors', sprintf('Second login step failed for %s from %s. %s', $user,
            rcube_utils::remote_ip(), $result > 0 ? 'Locked' : 'Wrong code'));

        $this->error = $result < 0 ? $this->gettext('wrongcode')
            : $this->gettext(['name' => 'locked', 'vars' => ['minutes' => (int) ceil($result / 60)]]);

        return false;
    }

    public function code_form($attrib)
    {
        $recovery = !empty($_REQUEST['_recovery']);
        $out = '';

        if ($this->error) {
            $out .= html::p(['class' => 'two-factor-error', 'role' => 'alert'], rcube::Q($this->error));
        }

        $out .= html::label(['for' => 'two-factor-code'], rcube::Q($this->gettext($recovery ? 'enterrecovery' : 'entercode')));
        $out .= $this->code_field($recovery);
        $out .= self::button('_verify', $this->rc->gettext('login'), 'mainaction');

        $form = $this->form($out, './?_task=login' . ($recovery ? '&_recovery=1' : ''));

        $other = html::a(['href' => './?_task=login' . ($recovery ? '' : '&_recovery=1')],
            rcube::Q($this->gettext($recovery ? 'useapp' : 'userecovery')));
        $cancel = $this->form(self::button('_cancel', $this->rc->gettext('cancel'), 'btn'), './?_task=login');

        return $form . html::div(['class' => 'two-factor-links'], $other . $cancel);
    }

    /*** Settings ***/

    public function settings_actions($args)
    {
        $args['actions'][] = [
            'action' => 'plugin.two_factor',
            'class' => 'two-factor',
            'label' => 'title',
            'title' => 'title',
            'domain' => 'two_factor',
        ];
        $this->include_stylesheet($this->local_skin_path() . '/two_factor.css');

        return $args;
    }

    public function settings_page()
    {
        $this->register_handler('plugin.body', [$this, 'settings_body']);
        $this->rc->output->set_pagetitle($this->gettext('title'));
        $this->rc->output->send('plugin');
    }

    public function settings_save()
    {
        $user = $_SESSION['username'];
        $on = $this->store()->enrollment($user) !== null;

        // Roundcube checks the request token only if the request has any POST data
        if ($_SERVER['REQUEST_METHOD'] != 'POST') {
            // nothing to save
        } elseif (!$on && isset($_POST['_start'])) {
            $this->store()->new_secret($user);
        } elseif (!$on && isset($_POST['_stop'])) {
            $this->store()->forget_new_secret($user);
        } elseif (!$on && isset($_POST['_enable'])) {
            $code = rcube_utils::get_input_string('_code', rcube_utils::INPUT_POST);
            if ($this->codes = $this->store()->enable($user, $code)) {
                $_SESSION[self::PASSED] = $this->store()->enrollment($user);
                $this->rc->output->show_message($this->gettext('enabled'), 'confirmation');
            } else {
                $this->error = $this->gettext('wrongcode');
            }
        } elseif ($on && isset($_POST['_forget'])) {
            $this->store()->forget_devices($user);
            $this->rc->output->show_message($this->gettext('forgotten'), 'confirmation');
        } elseif ($on && isset($_POST['_renew'])) {
            if ($this->check_code($user)) {
                $this->codes = $this->store()->renew_recovery_codes($user);
            }
        } elseif ($on && isset($_POST['_disable'])) {
            if ($this->check_code($user)) {
                $this->store()->disable($user);
                $this->rc->output->show_message($this->gettext('disabled'), 'confirmation');
            }
        }

        if ($this->error) {
            $this->rc->output->show_message($this->error, 'error');
        }

        $this->rc->overwrite_action('plugin.two_factor');
        $this->settings_page();
    }

    public function settings_body()
    {
        $user = $_SESSION['username'];

        if ($this->codes) {
            $title = $this->gettext('recoverycodes');
            $body = $this->text('saverecovery')
                . html::tag('ul', ['class' => 'two-factor-codes'],
                    implode('', array_map(static fn ($code) => html::tag('li', null, $code), $this->codes)))
                . html::p(['class' => 'two-factor-buttons'], html::a(['href' => './?_task=settings&_action=plugin.two_factor',
                    'class' => 'btn btn-primary'], rcube::Q($this->gettext('saved'))));
        } elseif ($this->store()->enrollment($user) !== null) {
            $title = $this->gettext('title');
            $left = $this->store()->count_recovery_codes($user);
            $devices = $this->store()->count_devices($user);
            $body = $this->text('statuson')
                . $this->form(
                    html::p(null, rcube::Q($this->gettext(['name' => 'devices', 'vars' => ['count' => $devices]])))
                    . ($devices ? self::button('_forget', $this->gettext('forget'), 'button') : '')
                )
                . $this->form(
                    html::p(null, rcube::Q($this->gettext(['name' => 'codesleft', 'vars' => ['count' => $left]])))
                    . html::label(['for' => 'two-factor-code'], rcube::Q($this->gettext('codetochange')))
                    . $this->code_field(true)
                    . html::p(['class' => 'two-factor-buttons'],
                        self::button('_renew', $this->gettext('renew'), 'button')
                        . self::button('_disable', $this->gettext('disable'), 'button'))
                );
        } elseif ($secret = $this->store()->pending_secret($user)) {
            $title = $this->gettext('setup');
            $body = $this->text('scan')
                . html::div(['class' => 'two-factor-qr'], $this->qr_code($user, $secret))
                . $this->text('typesecret')
                . html::p(null, html::tag('code', null, implode(' ', str_split($secret, 4))))
                . $this->form(
                    html::label(['for' => 'two-factor-code'], rcube::Q($this->gettext('confirmcode')))
                    . $this->code_field(false)
                    . html::p(['class' => 'two-factor-buttons'], self::button('_enable', $this->gettext('enable'), 'mainaction'))
                )
                . $this->form(self::button('_stop', $this->rc->gettext('cancel'), 'button'));
        } else {
            $title = $this->gettext('title');
            $body = $this->text('intro') . $this->text('introapps')
                . $this->form(self::button('_start', $this->gettext('setup'), 'mainaction'));
        }

        return html::div(['class' => 'box formcontainer scroller two-factor-settings'],
            html::div(['class' => 'boxtitle'], rcube::Q($title))
            . html::div(['class' => 'box formcontent'], $body));
    }

    private function qr_code($user, $secret)
    {
        $issuer = $this->rc->config->get('product_name');
        $uri = 'otpauth://totp/' . rawurlencode($issuer) . ':' . rawurlencode($user) . '?'
            . http_build_query(['secret' => $secret, 'issuer' => $issuer], '', '&', \PHP_QUERY_RFC3986);
        $svg = (new Writer(new ImageRenderer(new RendererStyle(220, 2), new SvgImageBackEnd())))->writeString($uri);

        // without the XML declaration
        return substr($svg, strpos($svg, '<svg'));
    }

    private function text($label)
    {
        return html::p(null, rcube::Q($this->gettext($label)));
    }

    private function code_field($letters)
    {
        return (new html_inputfield([
            'name' => '_code',
            'id' => 'two-factor-code',
            'class' => 'form-control',
            'maxlength' => 20,
            'inputmode' => $letters ? 'text' : 'numeric',
            'autocomplete' => $letters ? 'off' : 'one-time-code',
            'autocapitalize' => $letters ? 'characters' : 'off',
            'spellcheck' => 'false',
            'required' => true,
            'autofocus' => $this->rc->task == 'login',
        ]))->show('');
    }

    private function form($content, $action = './?_task=settings&_action=plugin.two_factor-save')
    {
        $token = new html_hiddenfield(['name' => '_token', 'value' => $this->rc->get_request_token()]);

        return html::tag('form', ['method' => 'post', 'action' => $action, 'autocomplete' => 'off'], $token->show() . $content,
            ['method', 'action', 'autocomplete']);
    }

    private static function button($name, $label, $class)
    {
        return html::tag('button', ['type' => 'submit', 'name' => $name, 'value' => 1, 'class' => $class], rcube::Q($label),
            ['type', 'name', 'value', 'class']);
    }

    /*** Helpers ***/

    // Shows the login page, which is where the code is asked for too
    private function back_to_login()
    {
        if ($this->rc->output->ajax_call || !empty($_REQUEST['_framed'])) {
            $this->rc->output->command('session_error', $this->rc->url(['_task' => 'login']));
            $this->rc->output->send('iframe');
        } elseif ($_SERVER['REQUEST_METHOD'] == 'GET') {
            $this->rc->output->redirect(['_task' => 'login'], 0, true);
        }
    }

    private function device_token()
    {
        $token = $_COOKIE[self::COOKIE] ?? '';

        return is_string($token) ? $token : '';
    }

    private function set_device_cookie($token)
    {
        rcube_utils::setcookie(self::COOKIE, $token, time() + two_factor_store::DEVICE_LIFETIME);
    }

    private function forget_device()
    {
        if (($token = $this->device_token()) !== '') {
            $this->store()->forget_device($token);
            rcube_utils::setcookie(self::COOKIE, '', time() - 60);
        }
    }

    // If the database can't be opened, this throws and nobody gets in
    private function store()
    {
        return $this->store ??= new two_factor_store($this->rc->config->get('two_factor_db'));
    }
}
