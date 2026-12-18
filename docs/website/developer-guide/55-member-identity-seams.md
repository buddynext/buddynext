# Member Identity Seams - avatar, name, profile URL, cover

How a plugin (third-party **or** one of ours) reads a member's community identity
from BuddyNext, and the contract BuddyNext follows so you can rely on the result.

If you need a member's avatar, display name, profile link or cover on your own
screen, call the helper below. Do **not** read the usermeta keys directly and do
**not** re-implement avatar resolution - the keys and the resolution order are
BuddyNext's to change, and code that reaches around these seams is exactly what
drifts out of sync the next time either side moves.

## The pull seams

All four are plain global functions, available once BuddyNext has loaded
(`plugins_loaded`). Each is safe to call for any user id and returns a sensible
value rather than throwing when something is missing.

| Function | Returns | Notes |
|---|---|---|
| `buddynext_user_avatar_url( int $user_id, int $size = 96 )` | Absolute URL or `data:` URI | **Never empty** for a real user - BuddyNext supplies a generated initials image when nobody has a photo. |
| `buddynext_member_url( int $user_id )` | Absolute profile URL, or `''` | The member's community profile page. |
| `buddynext_member_label( int $user_id, string $fallback = '' )` | Display name | The name BuddyNext shows for the member. `$fallback` (default an em dash) is returned only for `$user_id` 0, a system actor; a deleted account reads `Deleted member (#id)`. |
| `buddynext_user_cover_url( int $user_id )` | Cover URL, or `''` | Custom cover, else the site default; `''` means "use your own fallback". |

```php
// In your plugin - render a member the way the community does.
if ( function_exists( 'buddynext_user_avatar_url' ) ) {
	$avatar = buddynext_user_avatar_url( $user_id, 48 );      // always a usable URL
	$name   = buddynext_member_label( $user_id, 'Member' );
	$link   = buddynext_member_url( $user_id );               // '' if unavailable

	printf(
		'<a href="%s"><img src="%s" width="48" height="48" alt="%s"> %s</a>',
		esc_url( $link ),
		esc_url( $avatar ),
		esc_attr( $name ),
		esc_html( $name )
	);
}
```

### Why `buddynext_user_avatar_url()` and not the usermeta

`buddynext_user_avatar_url()` runs the standard WordPress `get_avatar_url()`
pipeline, which BuddyNext powers. That means it returns the member's **resolved**
avatar under the shared-surface precedence (see below): a real photo - a
BuddyNext upload, or a sibling plugin's such as MediaVerse - wins, and only when
the member has none does BuddyNext hand back a deterministic initials image. You
get the same face the community itself shows, and never an empty string.

If all you want is an `<img>`, core `get_avatar( $user_id, $size )` also runs the
same pipeline and is perfectly fine to use directly.

## Member handles

The handle is the string a member types after `@` to mention someone. It is WordPress's `user_nicename`, or the member's custom profile slug (`bn_profile_slug`) when they set one. `BuddyNext\Profile\Handle` is the shared contract; use it instead of writing your own mention parser:

| Member | Purpose |
|---|---|
| `Handle::CHARSET` | The allowed characters, `a-zA-Z0-9_-`. |
| `Handle::mention_regex()` | The one mention-matching PCRE pattern (an `@` that opens a token, so email addresses are not mentions). |
| `Handle::MIN_LENGTH` / `Handle::MAX_LENGTH` | 3 and 30; filterable as a pair with `buddynext_handle_length_bounds` (`array{0:int,1:int}`). |
| `Handle::validate( string $handle )` | `true` or a `WP_Error` for charset and length. |
| `Handle::resolve( string $handle )` | The `WP_User` a handle belongs to (custom slug, then `user-{id}`, then nicename, then login), or `null`. |
| `Handle::current( int $user_id )` | The handle the member is using now. |
| `Handle::set( int $user_id, string $handle )` | Change a handle, `true` or `WP_Error`. |
| `Handle::default_for( WP_User $user )` | The handle a member gets when they have not chosen one: the username as a slug, or, when the username is an email address, the display name, then first and last name, then `user-{id}` (never the address or its local part). |
| `Handle::name_handle( array $names, string $login, string $email, int $user_id )` | A free handle from the first usable name, or `user-{id}`. Skips a name with an `@`, a name that is just the username, and a name whose slug is the whole address; a name equal to the local part is used. |
| `Handle::apply_default( int $user_id, string $handle )` | Puts a member on a handle nobody chose (`user-{id}` when `$handle` cannot be had) and records the old one in the history. Used for new accounts, BuddyNext signup and the 1.3.1 upgrade. |
| `Handle::apply_default( int $user_id, string $handle, bool $keep_old = true )` | With `$keep_old` false (BuddyNext signup, social and provisioned accounts) the never-shown login-shaped nicename is left out of the history, so `/members/<login>/` is a 404; it stays reserved because no member may claim another member's username. |
| `Handle::hide_email_name( int $user_id )` | Replaces a display name that is an email address with the member's first and last name, or their handle. Runs on `user_register` and in the 1.3.1 upgrade step. |
| `Handle::reindex_on_identity_change()` (`profile_update`) | Refreshes a member's search index entry whenever a save changes their display name or handle, whichever path made the save. |
| `Handle::keep_email_out_of_name()` (`wp_pre_insert_user_data`) | Keeps an email address out of a display name saved on an existing account (profile.php offers the username as a choice; imports and shop plugins update accounts with it). The name becomes the first and last name, the handle, or `user-{id}`. |
| `Handle::linked_previous_owner( string $handle )` | The member who used a handle before, for profile URLs and mentions. Returns null for an old handle built from that member's email address, which stays reserved. |

Known limits of the 1.3.1 handle rules:

- A mention that matches a member's username still reaches them (`Handle::resolve()` falls back to the login), so `@<local part>` finds a member whose login was built from their email; this predates 1.3.1.
- Resetting the handle of a member whose login was built from their email's local part puts them back on that login, because `Handle::default_for()` builds name-based handles only for email usernames.
- An old handle equal to the email's local part (for example `jane-doe` for `jane.doe@...`) counts as email-derived, so after the member picks another handle the old link returns 404 instead of following them.

### Shaping member handles and profile URLs

A member's handle is also the last part of their profile URL (`/members/{handle}/`), so the handle is the one place to shape both. Set it with `Handle::set()`, which checks the charset, length and uniqueness and stores it as `bn_profile_slug`. Every surface then follows: the profile URL, @mentions, the typeahead and `Handle::resolve()`.

There is deliberately no filter on the displayed handle. A filter that changes what BuddyNext prints without changing what `Handle::resolve()` accepts would produce links and mentions that point at nobody. Store the handle instead:

```php
// Give new members a handle built from their first and last name.
add_action( 'user_register', function ( int $user_id ): void {
	$user   = get_userdata( $user_id );
	$handle = sanitize_title( $user->first_name . '-' . $user->last_name );
	$set    = \BuddyNext\Profile\Handle::set( $user_id, $handle );
	if ( is_wp_error( $set ) ) {
		// Taken, too short or too long: the member keeps the default handle.
	}
} );
```

## Overriding what BuddyNext returns

To change the avatar BuddyNext resolves for a user - a custom avatar plugin, an
SSO photo, a per-site rule - hook the `buddynext_avatar_url` filter and return an
absolute URL. Returning `''` (the default) means "I have nothing, let BuddyNext
decide".

```php
add_filter( 'buddynext_avatar_url', function ( string $url, int $user_id ): string {
	$mine = my_plugin_avatar_for( $user_id );
	return $mine ?: $url;   // never clobber a URL another source already set
}, 10, 2 );
```

That filter is the single override point: it feeds both
`buddynext_user_avatar_url()` and every core `get_avatar()` surface (comments, the
admin user list, REST embeds), so you set an avatar once and it appears
everywhere.

## When the uploaded file is gone

A member's upload is stored as a URL. If the file behind it is removed (a cleanup,
a restore, a migration that missed the folder), BuddyNext shows the initials avatar
instead of a broken image, and profile completion asks for a photo again. The stored
URL is kept, so putting the file back brings the photo back.

Only URLs under the uploads folder are checked. A site that serves uploads from
somewhere else and removes the local copies (an offload plugin) tells BuddyNext the
file is there:

```php
add_filter( 'buddynext_avatar_file_exists', function ( bool $exists, string $url, int $user_id ): bool {
	return true; // uploads live in the bucket, never on this server
}, 10, 3 );
```

## The contract these seams honour: own, share, provide

BuddyNext is the community layer on top of the whole plugin family, so on a
BuddyNext-first site it hooks shared WordPress surfaces (avatars, mail identity,
templates) for the entire site. Being that hub means **integrate, never clobber**.
Every BuddyNext filter on a surface something else also touches plays one of three
roles:

- **Own** - a surface BuddyNext is authoritative for (its own routes, its own
  emails, its hub pages). BuddyNext wins, but *scoped*: the override applies only
  within its own context or send, never leaves a global filter altering another
  plugin's context, and ships an opt-out filter. (Example: BuddyNext sets
  `wp_mail_from` only for the duration of its own send, at `PHP_INT_MAX`, with
  `buddynext_email_identity_priority` to opt out.)
- **Share** - a core surface many plugins fill with real member data (avatars).
  BuddyNext runs **late**, **defers** to any real value an earlier filter set, and
  contributes only a **fallback**. A generated placeholder never outranks a real
  photo. (See the precedence table in
  [MediaVerse Surface Ownership](54-mediaverse-surface-ownership.md#avatars-shared-by-precedence).)
- **Provide** - BuddyNext exposes its identity through the `buddynext_*` helpers
  and filters on this page, so a plugin that wants the community avatar/name/URL
  **pulls** it. Pull, not push - BuddyNext never forces its avatar onto your
  plugin's surfaces.

The practical upshot for you: read identity through the pull seams, override
through `buddynext_avatar_url`, and if you register your own filter on a shared
core surface, run it late and defer to a value already set - never let a
placeholder win over someone's real data.

## See also

- [MediaVerse Surface Ownership](54-mediaverse-surface-ownership.md) - the
  avatar precedence in full, and the build-time guard that enforces it.
- [Hooks: members, profiles, social](28-hooks-members-profiles-social.md) - the
  profile-image *upload* filters (size and dimension caps).
- [Extending cookbook](41-extending-cookbook.md) - worked integration recipes.
