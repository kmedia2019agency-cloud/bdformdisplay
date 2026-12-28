=== BDFormDisplay ===
Contributors: kmedia
Tags: breakdance, forms, submissions, dashboard
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 1.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Shows the latest Breakdance form submissions in a WordPress Dashboard widget.

== Description ==

Adds a "Form Submissions" widget to the WordPress Dashboard listing the 5 most recent
submissions saved by Breakdance forms (forms need the "Store Submission" action turned on).

* Unread count in the widget title.
* Filter by form, or show unread only.
* Click a submission to see every answer. Opening it does not change it.
* Mark as read button on every unread submission, and Mark all as read (all forms, or the form you are viewing).
* Reply by email or call buttons open your own mail app or phone – nothing is sent automatically.
* Mark as unread again from inside a submission. Marked submissions stay in the list until you reload or change the filter.
* Links to Breakdance's own Form Submissions screens for users allowed to open them.

= Who can see it =

Administrators and Editors (on activation they are given the `bdformdisplay_view_submissions`
capability), plus anyone who already has Breakdance's own form-submission capability.
Change the roles with the `bdfd_roles` filter; the change is applied on the next admin page load. Editors can see and mark
submissions in the widget but can only open Breakdance's full screens if Breakdance allows them.

= Security =

* Runs only inside wp-admin; no front-end output and no public endpoints.
* Every request is checked for a logged-in user with the capability and a valid WordPress nonce.
* Submitted values are output as plain text only; email and phone links are validated.
* Read/unread changes are written directly, so no other plugin hooks (emails, notifications) run because of them.
* Deleting a submission is only offered to users who can manage Breakdance's own Form Submissions screens (administrators by default). It moves the submission to the Trash, from where it can be restored.
* Deactivating removes the capability; deleting the plugin removes it too. Submissions are never deleted when the plugin is deactivated or removed.

== Installation ==

1. Plugins > Add New > Upload Plugin, choose the zip, Install, Activate.
2. Breakdance must be active.
3. Open the Dashboard.

== Changelog ==

= 1.2.1 =
* New: Delete button on each submission (administrators only). It moves the submission to the Trash, after a confirmation.
* Reply by email links no longer accept addresses carrying extra mailto fields.
* Author credit corrected to Kmedia.

= 1.2.0 =
* Network activation and deactivation on multisite now apply to every site in the network.
* Roles are re-applied automatically after an update, when a new network site is added, and when the `bdfd_roles` filter changes. Roles removed from the filter lose access; capabilities granted by hand are left alone.
* Added an Update URI header so WordPress never offers a different plugin with the same folder name as an update.
* The list of forms for the filter tabs is cached, so the Dashboard stays quick with many submissions.
* Better sender names: prefers a "Name" field, joins "First name" and "Last name", and ignores fields like "Company name".
* Clicking Mark as read / unread quickly can no longer leave the saved status different from what the widget shows.
* "x mins ago" times now stay current while the Dashboard is open.
* Screen readers now hear the unread count when it changes.

= 1.1.1 =
* Fixed: switching filters quickly could show results for an earlier filter.
* Fixed: PHP warning if a submission's stored data could not be read.
* Mark all as read now rejects an invalid form filter instead of treating it as all forms.
* Deleting the plugin on multisite now removes the capability from every site.

= 1.1.0 =
* Mark as read button on each unread submission.
* Mark all as read (respects the form filter).
* Opening a submission no longer marks it as read.

= 1.0.0 =
* First release.
