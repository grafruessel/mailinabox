#!/bin/bash
# Webmail with Roundcube
# ----------------------

source setup/functions.sh # load our functions
source /etc/mailinabox.conf # load global vars
source tools/hash_cache.sh # load hashes

# ### Installing Roundcube

# We install Roundcube from sources, rather than from Ubuntu, because:
#
# 1. Ubuntu's `roundcube-core` package has dependencies on Apache & MySQL, which we don't want.
#
# 2. The Roundcube shipped with Ubuntu is consistently out of date.
#
# 3. It's packaged incorrectly --- it seems to be missing a directory of files.
#
# So we'll use apt-get to manually install the dependencies of roundcube that we know we need,
# and then we'll manually install roundcube from source.

# These dependencies are from `apt-cache showpkg roundcube-core`.
echo "Installing Roundcube (webmail)..."
apt_install \
	dbconfig-common \
	php"${PHP_VER}"-cli php"${PHP_VER}"-sqlite3 php"${PHP_VER}"-intl php"${PHP_VER}"-common php"${PHP_VER}"-curl \
	php"${PHP_VER}"-gd php"${PHP_VER}"-pspell php"${PHP_VER}"-mbstring php"${PHP_VER}"-xml libjs-jquery libjs-jquery-mousewheel libmagic1 \
	sqlite3 publicsuffix

# Install Roundcube from source if it is not already present or if it is out of date.
# Combine the Roundcube version number with the commit hash of plugins to track
# whether we have the latest version of everything.
# For the latest versions, see:
#   https://github.com/roundcube/roundcubemail/releases
#   https://github.com/mfreiholz/persistent_login/commits/master
#   https://github.com/stremlau/html5_notifier/commits/master
#   https://github.com/mstilkerich/rcmcarddav/releases
# The easiest way to get the package hashes is to run this script and get the hash from
# the error message.
#

VERSION=$(echo "${roundcube_version[-1]}") # always the latest version in the roundcube_version array, located in hash_cache.sh
HASH=$(echo "${roundcube_hash_sha256[-1]}")
PERSISTENT_LOGIN_VERSION=bde7b6840c7d91de627ea14e81cf4133cbb3c07a # version 5.3
HTML5_NOTIFIER_VERSION=68d9ca194212e15b3c7225eb6085dbcf02fd13d7 # version 0.6.4+
CARDDAV_VERSION=$(echo "${carddav_version[-1]}") # always the latest version in the carddav_version array, located in hash_cache.sh
CARDDAV_HASH=$(echo "${carddav_hash_sha256[-1]}")

PERSISTENT_LOGIN_PATCH=$(sha256sum conf/roundcube-persistent-login.patch | cut -c1-12) # our changes to that version

UPDATE_KEY=$VERSION:$PERSISTENT_LOGIN_VERSION:$PERSISTENT_LOGIN_PATCH:$HTML5_NOTIFIER_VERSION:$CARDDAV_VERSION

# paths that are often reused.
RCM_DIR=/usr/local/lib/roundcubemail
RCM_PLUGIN_DIR=${RCM_DIR}/plugins
RCM_CONFIG=${RCM_DIR}/config/config.inc.php

needs_update=0 #NODOC
if [ ! -f /usr/local/lib/roundcubemail/version ]; then
	# not installed yet #NODOC
	needs_update=1 #NODOC
elif [[ "$UPDATE_KEY" != $(cat /usr/local/lib/roundcubemail/version) ]]; then
	# checks if the version is what we want
	needs_update=1 #NODOC
fi
if [ $needs_update == 1 ]; then
  # if upgrading from 1.3.x, clear the temp_dir
  if [ -f /usr/local/lib/roundcubemail/version ]; then
    if [ "$(cat /usr/local/lib/roundcubemail/version | cut -c1-3)" == '1.3' ]; then
      find /var/tmp/roundcubemail/ -type f ! -name 'RCMTEMP*' -delete
    fi
  fi

	# install roundcube
	wget_verify \
		https://github.com/roundcube/roundcubemail/releases/download/${VERSION}/roundcubemail-$VERSION-complete.tar.gz \
		${HASH} \
		/tmp/roundcube.tgz
	tar -C /usr/local/lib --no-same-owner -zxf /tmp/roundcube.tgz
	rm -rf /usr/local/lib/roundcubemail
	mv /usr/local/lib/roundcubemail-$VERSION/ $RCM_DIR
	rm -f /tmp/roundcube.tgz

	# install roundcube persistent_login plugin
	git_clone https://github.com/mfreiholz/Roundcube-Persistent-Login-Plugin.git $PERSISTENT_LOGIN_VERSION '' ${RCM_PLUGIN_DIR}/persistent_login

	# Fix its token mode, which we turn on below: without the patch, two requests at the same
	# time or a lost answer, both common on phones, sign the user out on all devices.
	git -C ${RCM_PLUGIN_DIR}/persistent_login apply --whitespace=nowarn "$PWD/conf/roundcube-persistent-login.patch" || exit 1

	# install roundcube html5_notifier plugin
	git_clone https://github.com/kitist/html5_notifier.git $HTML5_NOTIFIER_VERSION '' ${RCM_PLUGIN_DIR}/html5_notifier

	# download and verify the full release of the carddav plugin
	wget_verify \
		https://github.com/mstilkerich/rcmcarddav/releases/download/v${CARDDAV_VERSION}/carddav-v${CARDDAV_VERSION}.tar.gz \
		${CARDDAV_HASH} \
		/tmp/carddav.tar.gz

	# unzip and cleanup
	tar -C ${RCM_PLUGIN_DIR} -zxf /tmp/carddav.tar.gz
	rm -f /tmp/carddav.tar.gz

	# record the version we've installed
	echo $UPDATE_KEY > ${RCM_DIR}/version
fi

# Install our own skin next to Roundcube's standard skin, which it extends. This runs
# every time, because an update of Roundcube deletes it and the skin can change alone.
# Its stylesheets are built from Roundcube's: after raising the Roundcube version,
# run conf/roundcube-skin/build.sh and commit the result.
rm -rf ${RCM_DIR}/skins/departures
cp -r conf/roundcube-skin/departures ${RCM_DIR}/skins/departures
chmod -R u=rwX,go=rX ${RCM_DIR}/skins/departures

# Install our plugin that gives the skin the first words of each message for the mail list.
rm -rf ${RCM_PLUGIN_DIR}/message_preview
cp -r conf/roundcube-skin/message_preview ${RCM_PLUGIN_DIR}/message_preview
chmod -R u=rwX,go=rX ${RCM_PLUGIN_DIR}/message_preview

# Install our plugin that gives the skin contact photos and logos of senders for the mail list.
# It keeps the logos in a folder of its own.
rm -rf ${RCM_PLUGIN_DIR}/sender_pictures
cp -r conf/roundcube-skin/sender_pictures ${RCM_PLUGIN_DIR}/sender_pictures
chmod -R u=rwX,go=rX ${RCM_PLUGIN_DIR}/sender_pictures
mkdir -p /var/cache/roundcube-sender-pictures
chown www-data:www-data /var/cache/roundcube-sender-pictures
chmod 700 /var/cache/roundcube-sender-pictures

# Install our plugin that gives the skin company, phone number and photo of each contact, and
# hides Roundcube's own address book while it's empty.
rm -rf ${RCM_PLUGIN_DIR}/contact_list
cp -r conf/roundcube-skin/contact_list ${RCM_PLUGIN_DIR}/contact_list
chmod -R u=rwX,go=rX ${RCM_PLUGIN_DIR}/contact_list

# Install our plugin for a second login step, which users can turn on under Settings. Its secrets
# are in a folder of their own in the user data, so they are in the backup and stay when the
# secret key below changes.
rm -rf ${RCM_PLUGIN_DIR}/two_factor
cp -r conf/roundcube-skin/two_factor ${RCM_PLUGIN_DIR}/two_factor
chmod -R u=rwX,go=rX ${RCM_PLUGIN_DIR}/two_factor
mkdir -p "$STORAGE_ROOT/mail/roundcube-2fa"
chown -R www-data:www-data "$STORAGE_ROOT/mail/roundcube-2fa"
chmod 700 "$STORAGE_ROOT/mail/roundcube-2fa"

# ### Configuring Roundcube

# Generate a secret key of PHP-string-safe characters appropriate
# for the cipher algorithm selected below.
SECRET_KEY=$(dd if=/dev/urandom bs=1 count=32 2>/dev/null | base64 | sed s/=//g)

# Create a configuration file.
#
# For security, temp and log files are not stored in the default locations
# which are inside the roundcube sources directory. We put them instead
# in normal places.
cat > $RCM_CONFIG <<EOF;
<?php
/*
 * Do not edit. Written by Mail-in-a-Box. Regenerated on updates.
 */
\$config = array();
\$config['log_dir'] = '/var/log/roundcubemail/';
\$config['temp_dir'] = '/var/tmp/roundcubemail/';
\$config['db_dsnw'] = 'sqlite:///$STORAGE_ROOT/mail/roundcube/roundcube.sqlite?mode=0640';
\$config['imap_host'] = 'ssl://localhost:993';
\$config['imap_conn_options'] = array(
  'ssl'         => array(
     'verify_peer'  => false,
     'verify_peer_name'  => false,
   ),
 );
\$config['imap_timeout'] = 15;
\$config['smtp_host'] = 'tls://127.0.0.1';
\$config['smtp_conn_options'] = array(
  'ssl'         => array(
     'verify_peer'  => false,
     'verify_peer_name'  => false,
   ),
 );
\$config['support_url'] = 'https://mailinabox.email/';
\$config['product_name'] = '$PRIMARY_HOSTNAME Webmail';
\$config['cipher_method'] = 'AES-256-CBC'; # persistent login cookie and potentially other things
\$config['des_key'] = '$SECRET_KEY'; # 37 characters -> ~256 bits for AES-256, see above
\$config['plugins'] = array('two_factor', 'html5_notifier', 'archive', 'zipdownload', 'password', 'managesieve', 'jqueryui', 'persistent_login', 'carddav', 'message_preview', 'sender_pictures', 'contact_list'); # two_factor must come first, contact_list after carddav
\$config['two_factor_db'] = '$STORAGE_ROOT/mail/roundcube-2fa/two_factor.sqlite';
\$config['sender_pictures_server'] = '$PRIMARY_HOSTNAME'; # whose DMARC results to trust
\$config['sender_pictures_cache'] = '/var/cache/roundcube-sender-pictures';
\$config['skin'] = 'departures';
\$config['login_autocomplete'] = 2;
\$config['login_username_filter'] = 'email';
\$config['password_charset'] = 'UTF-8';
\$config['junk_mbox'] = 'Spam';
/* ensure roudcube session id's aren't leaked to other parts of the server */
\$config['session_path'] = '/mail/';
/* prevent CSRF, requires php 7.3+ */
\$config['session_samesite'] = 'Strict';
\$config['quota_zero_as_unlimited'] = true;
?>
EOF

# The file has the secret key, so only root and PHP may read it.
chown root:www-data $RCM_CONFIG
chmod 640 $RCM_CONFIG

# Configure "Keep me logged in" on the login page
#
# A device stays signed in until webmail hasn't been opened on it for 30 days. The cookie has
# only a random token that is replaced at each use. The password stays on the server, encrypted
# with the secret key above. That key changes with every setup run, which ends these logins.
cat > ${RCM_PLUGIN_DIR}/persistent_login/config.inc.php <<'EOF'
<?php
/* Do not edit. Written by Mail-in-a-Box. Regenerated on updates. */
$config['ifpl_login_expire'] = 60*60*24*30; // seconds
$config['ifpl_use_auth_tokens'] = true;
?>
EOF

# Configure CardDav
#
# Users can add address books of other services under Settings, CardDAV. The Nextcloud
# address book is set up here for everyone, so it's hidden there and can't be broken.
cat > ${RCM_PLUGIN_DIR}/carddav/config.inc.php <<EOF;
<?php
/* Do not edit. Written by Mail-in-a-Box. Regenerated on updates. */
\$prefs['_GLOBAL']['hide_preferences'] = false;
\$prefs['_GLOBAL']['suppress_version_warning'] = true;
\$prefs['Nextcloud'] = [
	'accountname' =>  'Nextcloud',
	'name'        =>  'Nextcloud (%N)',
	'username'    =>  '%u', // login username
	'password'    =>  '%p', // login password
	'ssl_noverify' => false,  // to allow our Lets Encrypt Certificate
	'hide'        =>  true, // not on the settings page
	'extra_addressbooks' => [
		[
			'url'          =>  'https://${PRIMARY_HOSTNAME}/cloud/remote.php/dav/addressbooks/users/%u/contacts/',
			'active'       =>  true,
			'readonly'     =>  false,
			'refresh_time' => '00:15:00',
			'fixed'        =>  [ 'username','password' ],
		],
	],
];
?>
EOF

# Create writable directories.
mkdir -p /var/log/roundcubemail /var/tmp/roundcubemail "$STORAGE_ROOT/mail/roundcube"
chown -R www-data:www-data /var/log/roundcubemail /var/tmp/roundcubemail "$STORAGE_ROOT/mail/roundcube"
chmod 750 "$STORAGE_ROOT/mail/roundcube" # sessions and login tokens have encrypted passwords

# Ensure the log file monitored by fail2ban exists, or else fail2ban can't start.
sudo -u www-data touch /var/log/roundcubemail/errors.log

# Password changing plugin settings
# The config comes empty by default, so we need the settings
# we're not planning to change in config.inc.dist...
cp ${RCM_PLUGIN_DIR}/password/config.inc.php.dist \
	${RCM_PLUGIN_DIR}/password/config.inc.php

tools/editconf.py ${RCM_PLUGIN_DIR}/password/config.inc.php \
	"\$config['password_minimum_length']=8;" \
	"\$config['password_db_dsn']='sqlite:///$STORAGE_ROOT/mail/users.sqlite';" \
	"\$config['password_query']='UPDATE users SET password=%P WHERE email=%u';" \
	"\$config['password_algorithm']='sha512-crypt';" \
	"\$config['password_algorithm_prefix']='{SHA512-CRYPT}';"

# so PHP can use doveadm, for the password changing plugin
usermod -a -G dovecot www-data

# Let PHP create SQLite's temporary journal file next to users.sqlite, which it needs
# to change a password. The permissions of users.sqlite itself are set in mail-users.sh.
chown root:www-data "$STORAGE_ROOT/mail"
chmod 775 "$STORAGE_ROOT/mail"

# Fix Carddav permissions:
chown -f -R root:www-data ${RCM_PLUGIN_DIR}/carddav
# root:www-data need all permissions, others only read
chmod -R 774 ${RCM_PLUGIN_DIR}/carddav

# Run Roundcube database migration script (database is created if it does not exist)
php"$PHP_VER" ${RCM_DIR}/bin/updatedb.sh --dir ${RCM_DIR}/SQL --package roundcube

# Create the table for the logins of persistent_login, and drop the logins that can't be
# decrypted anymore because the secret key has changed.
hide_output sqlite3 "$STORAGE_ROOT/mail/roundcube/roundcube.sqlite" ".read ${RCM_PLUGIN_DIR}/persistent_login/sql/sqlite.sql" 'DELETE FROM auth_tokens;'

chown www-data:www-data "$STORAGE_ROOT/mail/roundcube/roundcube.sqlite"
chmod 640 "$STORAGE_ROOT/mail/roundcube/roundcube.sqlite"

# Patch the Roundcube code to eliminate an issue that causes postfix to reject our sqlite
# user database (see https://github.com/mail-in-a-box/mailinabox/issues/2185)
sed -i.miabold 's/^[^#]\+.\+PRAGMA journal_mode = WAL.\+$/#&/' \
/usr/local/lib/roundcubemail/program/lib/Roundcube/db/sqlite.php

# Because Roundcube wants to set the PRAGMA we just deleted from the source, we apply it here
# to the roundcube database (see https://github.com/roundcube/roundcubemail/issues/8035)
# Database should exist, created by migration script
hide_output sqlite3 "$STORAGE_ROOT/mail/roundcube/roundcube.sqlite" 'PRAGMA journal_mode=WAL;'

restart_service php"$PHP_VER"-fpm
