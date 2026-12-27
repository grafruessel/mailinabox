Mail-in-a-Box for Ubuntu 26.04: what this fork changes
======================================================

This is an unofficial fork of [Mail-in-a-Box](https://github.com/mail-in-a-box/mailinabox) v78. It runs on Ubuntu 26.04, tightens login and mail security, and gives webmail its own theme.

It is based on the unmerged upstream pull request [#2603](https://github.com/mail-in-a-box/mailinabox/pull/2603) by David Blythe and contributors, with its history kept. The Mail-in-a-Box project doesn't support this fork, so please don't report its problems there.

Versions
--------

The official v78 installs only on Ubuntu 22.04. This fork installs only on Ubuntu 26.04.

| Component | Official v78 | This fork |
| --- | --- | --- |
| Ubuntu | 22.04 | 26.04 |
| PHP | 8.0 | 8.5 |
| Dovecot (mailboxes, IMAP) | 2.3 | 2.4 |
| Nextcloud (calendar, contacts) | 27.1.11 | 35.0.4 |
| Roundcube (webmail) | 1.6.20 | 1.7.7 |
| Z-Push (phone sync) | 2.7.7 | 2.8.0 |
| Python library `cryptography` (control panel) | 37.0.2 | 51.0.1 |

Install
-------

Start with a fresh Ubuntu 26.04 server. The official one-line installer doesn't work there.

	$ git clone https://github.com/grafruessel/mailinabox
	$ cd mailinabox
	$ sudo setup/start.sh

Update
------

Ubuntu's own packages update automatically. Roundcube, Nextcloud, Z-Push and the control panel change only when you update the fork and run setup again. In the folder you cloned:

	$ git fetch origin main
	$ git merge --ff-only FETCH_HEAD
	$ sudo setup/start.sh

Mail may pause briefly while setup runs. Don't follow the upgrade instructions that the control panel links to, because they are for the official version.

Fixes to the port
-----------------

These functions were broken in the upstream pull request and work here ([#1](https://github.com/grafruessel/mailinabox/pull/1)):

* **Quotas:** Dovecot 2.4 ignored the storage limit set for each user.
* **Mail filters:** personal and global filters pointed to a path that didn't exist.
* **Spam learning:** moving mail in or out of Spam taught the filter nothing. The scripts now run, and have 60 seconds instead of 10.
* **Spam rules:** SpamAssassin's daily rule updates are on.
* **Phone sync (ActiveSync):** logins failed because of a certificate check inside the server.
* **fail2ban:** failed IMAP, POP, ManageSieve, CardDAV and CalDAV logins are blocked again.
* **Packages:** everything comes from Ubuntu. packages.sury.org is added only when an existing box's Nextcloud has to be upgraded.

Control panel and setup
-----------------------

* The status checks accept DNSSEC and name servers run by an external DNS provider. A DS record that is really broken is still reported.
* The `cryptography` library was updated because the old version has known vulnerabilities. A private key file it can't read no longer stops the certificate functions.
* Setup no longer stops with a false "listed by Spamhaus" error when Spamhaus refuses to answer, as it does for public DNS resolvers.

Mail encryption and reports
---------------------------

* **SHA-1 refused:** ports 25, 465 and 587 no longer accept SHA-1 or SHA-224 signatures in the TLS 1.2 key exchange ([#5](https://github.com/grafruessel/mailinabox/pull/5)). A sender that supports nothing newer then delivers without encryption or not at all, depending on its settings. Outgoing mail is unchanged.
* **Notice about old servers:** the box emails the administrator after a day on which a mail server or mail app failed because of this ([#6](https://github.com/grafruessel/mailinabox/pull/6)). Security tests such as internet.nl appear in it too.
* **Weekly usage report:** it counts mail and logins again. It couldn't read the log format of Ubuntu 26.04 and Dovecot 2.4.

The allowed signature algorithms are a fixed list in `conf/postfix_smtpd_openssl.cnf`, so new ones have to be added by hand.

Login security
--------------

These changes are in [#7](https://github.com/grafruessel/mailinabox/pull/7).

* **User database:** the file with password hashes and two-factor secrets can be read only by the programs that use it, not by every program on the box.
* **Slow password guessing:** 50 wrong passwords from one address within a day lead to a one-hour block. Repeat blocks come sooner and last up to a day. Mail programs, webmail, the control panel and ActiveSync are counted separately. ActiveSync had no protection before.
* **Webmail:** a forged `X-Forwarded-For` header can no longer avoid a block or get someone else's address blocked.
* **Staying signed in to webmail:** with "Keep me logged in" ticked, a device stays signed in until webmail hasn't been opened on it for 30 days. The browser stores a random token instead of the encrypted password, and the token is replaced at each use. Signing out deletes it on the server, and changing the password makes it useless. An old token that turns up again signs the user's devices out, as it could be stolen. Running the setup, for example for an update, signs everyone out.
* **Two-step login for webmail:** each user can turn it on in webmail under Settings, Two-step login. After the password, webmail then asks for a code from an authenticator app or for one of ten recovery codes, and answers nothing before that. Every device needs a code once, also those that were signed in already.
	* Devices with "Keep me logged in" ticked aren't asked again until webmail hasn't been opened on them for 30 days. After running the setup they need the password, but no code. Signing out ends this.
	* Wrong codes count towards the blocks above. After five in a row, webmail also stops accepting codes for that user for a minute, and longer after each further one, up to an hour.
	* It protects webmail only. IMAP, SMTP, ActiveSync and Nextcloud still accept the password alone, so someone who knows it can still read the mail with a mail app. The control panel has a two-factor login of its own.
	* The secrets are in `mail/roundcube-2fa` in the user data, readable by root and the web server's PHP only, and are part of the backup.

To unblock an address:

	$ sudo fail2ban-client unban <address>

If someone is locked out of webmail's two-step login, run this in the folder you cloned:

	$ sudo tools/webmail-2fa.sh list
	$ sudo tools/webmail-2fa.sh unlock <email>   # after too many wrong codes
	$ sudo tools/webmail-2fa.sh off <email>      # back to the password alone

Webmail theme
-------------

Webmail uses a theme called Departures, with a light and a dark mode. It extends Roundcube's standard theme Elastic, which can still be chosen under Settings, Preferences, User Interface.

* On wide screens the mail list fills the window until a message is opened. The back arrow or Escape returns to it ([#2](https://github.com/grafruessel/mailinabox/pull/2)).
* The icons are Phosphor Icons ([#3](https://github.com/grafruessel/mailinabox/pull/3)).
* The list shows the first words of each message, and pointing at a row shows archive, read/unread, flag and delete ([#4](https://github.com/grafruessel/mailinabox/pull/4)).
* The menu is at the top, with the settings as an icon on the right. In the mail list on wide screens it also holds the search ([#8](https://github.com/grafruessel/mailinabox/pull/8)).
* Senders have a picture: the photo from your address book, else the logo of their domain, else a letter.
* Phones have the menu and the message actions at the bottom ([#9](https://github.com/grafruessel/mailinabox/pull/9)).
* Phones show more messages at once and have the site's icon at the top left of every view.
* The site's icon at the top left opens the inbox on every screen size.
* In dark mode, formatted messages with only black text have the dark background, and so has the editor. Messages with other colours stay on white ([#13](https://github.com/grafruessel/mailinabox/pull/13)).
* Contacts have the same view as the mail list, with photo, company, address and phone number.

**Address books:** users can add address books of other services that support CardDAV under Settings, CardDAV. The Nextcloud address book is set up for everyone and isn't listed there. The server keeps a copy of the contacts, and the service's password encrypted with the user's mail password. After changing the mail password, enter the service's password there again. Contact photos that a service only links to, instead of sending them, aren't shown. Roundcube's own "Personal Addresses" are hidden while they are empty and there is another address book to write to. Address books that users added themselves come first, and new contacts go to the first one unless another default is chosen under Settings, Preferences, Address Book.

**Privacy of logos:** the server fetches them and keeps them for 30 days, so the browser contacts no sender. The first message you see from a new domain makes the server contact that domain's website. It looks for a logo only if the message passed DMARC and isn't in the spam folder. A logo doesn't prove that a sender is honest.

After raising the Roundcube version, rebuild the theme with `conf/roundcube-skin/build.sh <roundcube folder>` (needs Node.js) and commit the result. The [theme's README](../conf/roundcube-skin/departures/README.md) has the details and licenses.

Not tested
----------

* Upgrading an existing Ubuntu 22.04 box. Only fresh installs were tested.
* A real certificate renewal with the new `cryptography` version.
* Logos that senders publish for mail (BIMI).
* Restoring a backup worked in a test, but `management/backup.py --verify` reported an error whose cause isn't known.

The [changelog](../CHANGELOG.md) has the short list of all changes.
