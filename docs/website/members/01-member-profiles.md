# Member Profiles

A member profile is the public page that represents a person in your community. It carries their avatar, cover photo, display name, bio, custom field details, and the buttons other people use to follow or connect with them.

![BuddyNext member profile - cover photo and avatar, display name and bio, profile field details, follow/connect actions, and the member's activity, spaces and connections.](../images/member-profile.webp)

![Editing your profile - Change cover and Change photo controls, plus name, headline and bio fields](../images/profile-edit.webp)

## Why use it

The profile is where trust starts. Before anyone follows a member, joins a conversation they started, or accepts a connection request, they look at that member's profile to decide who they are dealing with. A filled-out profile - a real photo, a clear name, a short bio - reads as a real person and gets more follows, more replies, and more connection accepts. A blank profile reads as a drive-by account and gets ignored.

For the site owner, strong profiles are what make a directory worth browsing and a community worth staying in. The more members who complete their profile, the more the whole space feels alive instead of empty. That is why BuddyNext shows members a completion bar that nudges them to finish (see Profile Completion) and gives owners control over the default look so even an unfinished profile still looks intentional.

For the member, the profile is the one place they control how the community sees them. Every field they fill in, and every privacy choice they make on those fields, is theirs to set.

## How it works (for members)

### Viewing your own profile and other members' profiles

Every member has a profile page at their own address. Open any member's profile to see their cover photo and avatar at the top, their display name and bio, their follower and connection counts, and the buttons to follow or connect with them. Below the header, their custom profile fields appear grouped into sections.

What you see on someone else's profile depends on your relationship with them. Each field can be set to show to everyone (Public), to logged-in members only (Members only), to followers only, to connections only, or to no one but the member (Only me). If a field is hidden from you, it simply does not appear. The group a field belongs to sets the ceiling, and each member picks their own field's audience up to that ceiling; new fields start at Members only.

Your own profile shows you an Edit Profile entry point so you can update any part of it. **Share profile** and **Share to feed** sit beside Edit Profile in the same row while there is room. If the row runs out of space, they fold into a **More** button from the end of the row. When nothing needs to fold, there is no More button. On someone else's profile, **More** always holds Mute, Restrict, Block and Report.

![Your own profile with Share profile and Share to feed beside Edit Profile](../images/profile-own-actions.webp)

**Locked profiles.** When a member limits who can see their profile, other people see a line saying who can see it: "Only followers can see this profile." or "Only connections can see this profile." Below it sits the action that would open it - **Follow**, **Connect** or an upgrade link, only when the site would accept that action. A member who only takes connection requests from followers has to be followed first, so Follow shows. Guests see a **Log in** button. If the viewer is blocked or suspended, the line reads "This profile is private." with no button.

**A profile that is not available.** A link to a member who does not exist, or whose profile is hidden from you (they blocked you, or they are suspended), opens the same neutral page in the community layout: "This profile isn't available", with a **Browse members** button to the member directory. The page says nothing about the member, so a hidden profile is never confirmed. Site staff and the member can still open it. If you blocked the member yourself, you see the **You blocked** page instead.

When a connection request is waiting, the header keeps Follow, Message and More in place beside the request instead of pushing them onto a new line, and the spacing under Accept and Decline matches the rest of the header.

### Editing your display name and bio

Open Edit Profile from your own profile. The edit form lists every field group with its fields.

- **Display name** is the name shown across the community. It cannot be left empty - if you clear it and save, the form keeps your previous name.
- **Bio** is a short description of yourself, up to 1000 characters.

Fill in or change any field, then save. A confirmation appears and your profile view updates with the new values.

Each field also has a privacy control next to it. The field's default is only a starting point, not a floor: you set your own field's audience anywhere up to the ceiling the group allows - opening it up to everyone, or narrowing it to connections only or just yourself. That choice is enforced everywhere the field is read.


### Uploading your avatar and cover photo

From your profile or the edit screen you can upload two images. On your own profile, **Edit cover** sits on the cover and **Edit avatar** on your picture, so either is one click away:

- **Avatar** - your profile picture, shown everywhere your name appears (the directory, the feed, comments, member cards).
- **Cover photo** - the wide banner across the top of your profile header. Choosing a new cover opens a window where you drag the picture to the part you want shown and zoom in (drag, scroll or use the slider; the arrow keys move it and plus and minus zoom). The window is the same shape as your real cover, so what you frame is what everyone sees.
- **Reposition** - with a cover already set, **Reposition** sits next to **Edit cover**, on your profile and on the edit screen. It opens the same window on your current picture so you can reframe it without uploading it again. On your profile, Apply saves the new framing at once. On the edit screen, Apply stages it and **Save changes** keeps it. Cancel changes nothing.

On a phone the cover buttons show their icons only.

**Use a photo you already uploaded.** Open one of your own photos (from your Media tab, an album or the feed), choose **More actions**, then **Use as profile photo** or **Use as cover photo**. The same crop or reposition window opens on that photo, and Apply saves it. Nothing is uploaded again. These two choices appear only on your own photos.

Pick an image and it uploads and replaces the current one immediately. If you have not uploaded an avatar, the community shows a fallback based on the site owner's avatar style setting (see Setting it up). If you have not uploaded a cover photo, the site's default cover is shown.


### Setting a username (your profile handle)

Your profile has a web address. By default it uses a system-assigned address, but you can claim a custom handle - a short, readable username that becomes part of your profile link.

When you type a handle, BuddyNext checks availability live as you type and tells you whether it is free or already taken before you save. A handle is accepted only when:

- It is between 3 and 30 characters.
- It uses only letters, numbers, underscores and hyphens.
- It is not already used by another member.
- It is not a reserved system address belonging to a different member.
- It is not a reserved word (see below).

A period is not allowed in a handle. If you type one (or a space), BuddyNext turns it into a hyphen as you type, so `john.doe` is saved as `john-doe` and the box never shows a handle the save would change. Handles are lowercase, so what you save is always a valid link and a working @mention.

#### Reserved handles

Some handles are held back so nobody can pose as the community or collide with one of its addresses. There are two tiers:

- **Route words** (`me`, `edit`, `settings`, `admin`, `search`, `new`, `all`, `page`) are used in BuddyNext's own addresses. Nobody can take them, administrators included.
- **Impersonation words** such as `support`, `administrator`, `moderator`, `staff`, `help`, `team` and `official` are refused for members. An administrator can still give one to a real staff account from the member's **Account** tab in wp-admin (see [Editing a Member from the Admin](14-admin-editing-a-member.md)).

The rules apply at every door: the sign-up form (including a typed username and the WordPress registration form), Edit Profile, the REST API and wp-admin. A member who already held one of these words before the rule existed keeps it. At sign-up, an email like `support@example.com` is never refused: the member simply gets `support2` instead, and can change it later. A developer can add words (a brand name, for example) with the `buddynext_reserved_profile_slugs` filter; see the [hooks reference](../developer-guide/28-hooks-members-profiles-social.md).


### The Profile Header block

The Profile Header block renders the top of a profile: cover photo, avatar, display name, bio, social links, the follower and connection stats, and the follow and connect buttons. Site owners place this block on the profile layout, and it shows the correct member's details automatically.

The block has two display options the owner can toggle when placing it:

| Option | What it does | Default |
| --- | --- | --- |
| Show stats | Shows the follower and connection counts in the header | On |
| Show actions | Shows the follow and connect buttons in the header | On |

The small row of details under the member's name (by default Location and Website) is not fixed. Each profile field has a **Show in the profile header** switch in **BuddyNext > People > Members directory > Profile Fields**, and the fields with that switch on, in their sort order, make up the row. See [Custom Profile Fields](02-profile-fields.md).

A related block, the Member Card block, shows a compact version of a member - avatar, name, and a follow button - for sidebars and widgets.

## Setting it up (for owners)

Profiles work out of the box. The settings below control how members appear when they have not uploaded their own images. They live under **BuddyNext > People > Members directory > Avatar & cover**.

| Setting | What it does | Default |
| --- | --- | --- |
| Default avatar style | What to show when a member has no uploaded avatar. `Initials` draws a colored circle with the member's initials and makes no network request. `Default image` shows a single image you upload for every member without an avatar. `Gravatar` uses the WordPress / Gravatar fallback. In all three, a member's own uploaded avatar still overrides the default. | Initials |
| Default avatar image | The image shown for members with no avatar. Only takes effect when the avatar style is set to `Default image`. Upload from the media library or paste an image URL. | Empty |
| Default cover photo | The banner shown on profiles where the member has not uploaded their own cover. Upload from the media library or paste an image URL. | Empty |

To remove a default avatar or cover image you previously set, use the remove control in the same tab and save.


## Good to know

- **An admin can edit a member's whole profile, not just their avatar.** Beyond removing an avatar, administrators can open any member from **BuddyNext > People > Members directory** and edit their display name, email, role, handle, avatar and cover photo, and every custom profile field - see [Editing a Member from the Admin](14-admin-editing-a-member.md). After an avatar removal, the member falls back to the site's default avatar style until they upload a new one. Members can always re-upload their own.
- **Handles are unique across the whole community.** No two members can hold the same handle, and the system-reserved address pattern is protected, so a member cannot claim an address that points to someone else. Reserved words are held back as described under Setting a username.
- **Privacy is enforced on read, not just on display.** When a field is set to followers-only or connections-only, it is filtered out for everyone who does not qualify, both on the profile page and in any connected app - so a hidden field is genuinely hidden, not just visually removed.
- **Empty profiles hide their own detail.** A field group with no filled values does not render, so a brand-new profile looks clean rather than showing a wall of blank rows. This is also why completing your profile matters - filled fields are what make the page worth visiting.
- **Author links go to the profile while it lists the author's posts.** With WB Member Blog active (so profiles have an **Articles** tab), wherever a theme or plugin links to a post's author - the byline and author box under a post, category and search results, an author archive header - the link opens that member's BuddyNext profile instead of a WordPress author archive. Without Member Blog the profile has no list of the author's posts, so bylines keep the WordPress author archive, which does. The `/author/` address itself still opens. The link stays on the WordPress address when the viewer is not allowed to see that profile (private or followers-only), so a byline never leads to a wall, and for wp-admin, the REST API, feeds and the sitemap. To keep WordPress author archives, turn off the **nav** aspect of the **Blog posts** integration under **BuddyNext > Integration Settings**, or return `false` from the `buddynext_author_link_to_profile` filter (it receives the author's user ID).

## Free vs Pro

Everything on this page - viewing profiles, editing display name and bio, avatar and cover uploads, custom fields with per-field privacy, claiming a handle with live availability checking, and the profile header and member card blocks - is part of BuddyNext free.

## What changed in 1.3.1

- **A name is never an email address.** If an account was created with only an email (an import or a shop plugin does this), the member's name is their first and last name, or their handle, never the address. New accounts get a name or handle at sign-up. The 1.3.1 update replaces names that were stored as addresses. Email addresses also never find a member in search.

## Related

- [Custom Profile Fields](02-profile-fields.md) - the fields that fill out the profile below the header
- [Profile Completion](03-profile-completion.md) - the bar that nudges members to finish their profile
- [Editing a Member from the Admin](14-admin-editing-a-member.md) - changing a member's profile and account from wp-admin
- [Following Members](06-following.md) - the one-way follow relationship the profile buttons trigger
- [Connecting With Members](07-connections.md) - the two-way connection the profile also offers
