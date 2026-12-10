# Editing a Member from the Admin

Every member's account and profile can be opened and changed directly from the admin - their display name, email, role, profile URL, avatar and cover photo, and every custom profile field they have (or have not) filled in. This is separate from a member editing their own profile: it needs the WordPress **manage_options** capability, so only administrators can do it, and it works even when the member cannot or will not fix something themselves.

![The wp-admin Edit Member view: the member hero with View Profile, Suspend and (when email verification is required) Mark email verified actions, and the Account tab with profile photo, account details, community role, member type, membership, and labels](../images/admin-edit-member.webp)

## Why use it

Support requests are the main reason this exists. A member locked out of their email, unable to clear a bad value from a required field, or asking you to fix a typo in their bio has no way to do any of that themselves if their account is stuck - and you should not have to sign in as them to help. Opening their record from **BuddyNext > People > Members directory** and using **Edit** gives you the same fields they would see on their own Edit Profile screen, from your own admin session.

## Where to find it

Go to **BuddyNext > People > Members directory**, find the member in the list, and select **Edit** in their row's actions (next to **View**, which opens their public profile in a new tab instead).

## What you can change

The edit screen is organized into an **Account** tab plus one tab per profile field group, matching the groups you have built (see [Custom Profile Fields](02-profile-fields.md)).

| Section | What you can change |
|---|---|
| Account - Profile Photo | Upload a new avatar, or remove the current one. Same 2 MB / JPEG, PNG, GIF, or WebP limit as a member's own upload. |
| Account - Cover Photo | Upload a new cover photo, or remove the current one. Same 5 MB limit as a member's own upload. |
| Account - Account | Display name, email address, WordPress role, the member's profile URL slug (their handle - see [Setting a username](01-member-profiles.md#setting-a-username-your-profile-handle)), and a **New password** for the member. |
| Account - Member Type, Membership, Labels | Rendered here by the relevant feature when it is active - see [Member Types](05-member-types.md) for the type dropdown. |
| Each profile field group's tab | Every field in that group, flat or repeater, with the same input control the member sees on their own Edit Profile form. |

Hero actions above the tabs also let you **send a password reset link**, **mark the member's email verified** (see [Email Verification](../accounts-access/04-email-verification.md)) and **suspend or unsuspend** the member, when those features are on.

Selecting **Save changes** submits everything on the page at once.

## Helping a member with their password

Two tools help a member who cannot sign in. Both are for other members only: your own password is changed in your own account settings, and your own edit screen shows a link there instead.

- **Send password reset link** (top of the screen) emails the member the same branded reset link they would get from **Forgot password** on the login page. They choose the new password themselves, so you never know it. A member can be sent 3 links in 15 minutes; after that the screen asks you to wait. If your site cannot send email, the screen says the link was not sent.
- **New password** (Account tab) sets a password for the member when you select **Save changes**. Leave it blank to keep the current one. It needs at least 8 characters, the same rule members follow. Saving it signs the member out on every device and emails them that their password changed.

Prefer the reset link: the member keeps a password only they know. Use **New password** when the member cannot receive email, then ask them to change it after they sign in.

## Opening this screen from a member's profile

When an administrator opens another member's **Edit Profile** page on the site, the **Account & settings** button there opens this screen for that member. On your own Edit Profile it opens your own account settings. Moderators who can edit profiles but have no wp-admin access do not see the button.

## Who can edit what

Editing follows WordPress's own rules for editing a user, so BuddyNext never lets someone change what WordPress would refuse them.

- **On a single site** an administrator can change everything on this screen.
- **On a multisite network**, a site administrator can edit a member's community data (profile fields, photos, member type) but needs WordPress's permission to change the account fields: **email, display name and profile URL** are read-only for them (a short hint says so) unless they hold the matching permission, and the **role** drop-down is disabled unless they may change that member's role. Saving a change they are not allowed to make is refused with a clear message instead of being skipped.
- **A network super admin** can only be edited by another super admin. A site administrator who opens one is told so and nothing is saved.
- **Reserved handles.** An administrator can give a staff account a reserved word such as `support` or `staff` in the **Profile URL** field. Words BuddyNext uses in its own addresses (`me`, `settings`, `edit`, `search`, `new`, `all`, `page`, `admin`) stay blocked for everyone. A member who already holds a reserved word can still be edited for unrelated changes. A refused word is reported as reserved, not as taken.
- **Clearing the Profile URL.** Empty the field and save to drop a custom handle: the member goes back to the default, which is based on their username (or `user-` and their account number when the username has no usable letters). Their old handle keeps reaching their profile. If another member now holds the default, the save is refused and says so. See [Member Profiles](01-member-profiles.md#setting-a-username-your-profile-handle).

## Good to know

- **The Active tab leaves out suspended members.** **Active** lists members who are not suspended, so its count is **All** minus **Suspended**.
- **Avatars in lists.** The Members list and the edit screen show each member's own photo, not initials only. The Email Log and member search show them too.
- **A photo that cannot be processed is reported.** If the image editor cannot process an avatar or cover, the rest of your edit is still saved and the notice tells you which photo was not. Uploads are checked by the file's real contents, not the type the browser reports.
- **You cannot suspend your own account.** An administrator suspending themselves is refused, and on a network a site administrator cannot suspend a network super admin.
- **Password tools follow WordPress's rules too.** They need permission to edit that member, so on a network only a super admin can reset a super admin's password.

- **The same validation applies.** A save goes through the identical profile-save logic a member's own edit uses - a required field left empty, an out-of-range number, or a malformed value is rejected with the same message, attributed to the same field, rather than silently accepted from the admin screen.
- **The whole save is atomic.** If any field fails validation, nothing on the page is saved - not even the fields that were fine. This avoids a half-written profile that no longer matches what you see on screen. Fix the flagged field and save again.
- **Email and profile-URL changes are checked for conflicts.** An email already used by another account, or a handle already taken, is rejected rather than silently applied - see [Setting a username](01-member-profiles.md#setting-a-username-your-profile-handle) for the handle rules.
- **You edit values, not privacy.** This screen changes what a field holds; it does not change who is allowed to see it. Each field's audience stays whatever the member (or the field's default) has set - see [Custom Profile Fields](02-profile-fields.md).
- **Repeater entries work the same way.** Work Experience, Education, or any repeating group you have built can be edited entry by entry, and new entries can be added, from the group's tab.
- **This is not the same as the WordPress user-profile screen.** wp-admin's own **Users > Edit User** screen still exists and edits the WordPress account directly; this BuddyNext screen is where you edit the community-facing profile the member and everyone else actually sees.

## Exporting members

The **Export CSV** button at the top of **BuddyNext > People > Members directory** downloads the members you are looking at as a CSV file (ID, login, email, display name, registered date, whether the member is suspended, and member type). It follows the search, role, **member type** and the Active or Suspended tab you have chosen above the list, so choosing a type and exporting gives you, for example, all your Professionals as a spreadsheet. With no filter it downloads every member. Dates in the file read in your site's timezone (**Settings > General**). Because members choose their own display names, a cell that starts with `=`, `+`, `-` or `@` is written with a leading single quote so a spreadsheet shows it as plain text and never runs it as a formula. The moderation log export is written the same way.

## Free vs Pro

Editing a member's account and profile fields from the admin, including avatar and cover management, is part of BuddyNext free. Advanced Pro field types (Location, extended date, advanced number, advanced multi-select) render here with their own input controls once Pro is active, the same as they do on a member's own Edit Profile form - see [Advanced Profile Field Types (Pro)](../pro/09-advanced-profile-fields.md).

## Related

- [Member Profiles](01-member-profiles.md) - the profile a member edits themselves, and the handle rules this screen also enforces
- [Custom Profile Fields](02-profile-fields.md) - the groups and fields that fill each tab
- [Member Types](05-member-types.md) - the type dropdown that appears in the Account tab
- [Email Verification](../accounts-access/04-email-verification.md) - marking a member verified from this same screen
- [Member Directory](04-member-directory.md) - the admin members list this screen opens from
