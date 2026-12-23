=== File Manager | File Explorer ===
Contributors: contactjavas
Tags: file manager, file explorer, files, zip, rest api
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.4
Stable tag: 0.3.0
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Manage the files of your WordPress site from wp-admin or over a REST API, without FTP or SSH.

== Description ==

Browse, preview, edit, rename, copy, move, delete, upload and download files, change permissions, and create or extract zip archives. Everything works in a full-screen file manager in wp-admin and over a REST API.

**This plugin gives administrators (super admins on multisite) write access to the files of the site.** Keep the number of administrators low and use strong passwords and two-factor authentication.

= Safety =

* Every path is limited to the WordPress directory.
* PHP and other executable files can't be created, uploaded, extracted or edited.
* Core files, `.htaccess` and this plugin can't be changed.
* `wp-config.php`, `.env` and their copies can't be read or copied. The site owner can unlock editing of `wp-config.php` with a constant.
* `DISALLOW_FILE_MODS` makes the plugin read-only.

= Requirements =

* PHP 8.4 or later, with the `zip` extension for archives.
* Direct filesystem access. FTP and SSH transports aren't supported.

= Privacy =

The plugin sends nothing to other servers and stores nothing in the database. Pinned folders and recent files are kept in your browser.

= Source code =

The admin interface in `build/` is compiled from the `ui/` directory of the public repository, with build instructions in its README: [github.com/usefulteam/file-explorer](https://github.com/usefulteam/file-explorer). The licenses of the bundled packages are in `build/licenses.md`.

== Installation ==

1. Upload the plugin zip under Plugins > Add New > Upload Plugin.
2. Activate it. On multisite, do that in the network admin.
3. Open File Explorer in the admin menu.

== Frequently Asked Questions ==

= Can I edit PHP files? =

No. PHP files can be viewed, but not created or edited. The only exception is `wp-config.php`, if you unlock it.

= How do I edit wp-config.php? =

Add `define( 'FILE_EXPLORER_EDIT_WP_CONFIG', true );` to the file yourself, over FTP, SSH or your hosting panel. The file is checked for PHP syntax errors before it's saved. Remove the line when you're done.

= Can I restore a deleted file? =

No. There's no trash, so deleting is permanent. The interface always asks first.

== Changelog ==

= 0.3.0 =

* Add a full-screen file manager in wp-admin.
* Add REST endpoints to create directories, to read, create and save text files, and to download files.
* Block reading and copying of all `wp-config` copies, such as `wp-config.bak`.
* Allow editing `wp-config.php` when the site owner sets `FILE_EXPLORER_EDIT_WP_CONFIG`.
* On multisite, the plugin can only be activated for the whole network.

= 0.2.0 =

* Require PHP 8.4 and harden paths, permissions, uploads and archives.
