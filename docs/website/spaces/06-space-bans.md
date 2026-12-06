# Space Bans

A space ban removes a member from a single space and blocks them from rejoining it, without touching their account anywhere else on the site. Space owners and moderators control their own ban list per space.

## Why use it

Most disruption in a community is local. Someone is fine in the rest of the site but keeps derailing one space, ignoring its rules, or harassing its members. A site-wide suspension would be too heavy for that, and removing the member without a ban only buys you a few minutes, because they can rejoin the moment they notice.

A per-space ban is the right-sized tool. It lets the people who run a space keep it safe on their own terms: the banned member loses access to that space and cannot come back, while the rest of their experience on the site continues normally. Owners and moderators do not need a site administrator to step in for a problem that belongs to their space, and the wider community is never disrupted by a local cleanup.

For members, the result is a calmer space. The person causing problems is gone and stays gone, so conversations can continue without the same disruption returning an hour later.

## How it works (for members)

These actions are for a space owner or moderator. Regular members do not see ban controls.

### Ban a member

1. Open the space, go to its settings, and select the Members tab.
2. Find the member in the roster.
3. Choose **Ban**. You will be asked to confirm, since the member will not be able to rejoin.
4. Optionally, type a reason in **Reason for the ban** (up to 500 characters). It shows under the member in the Banned members list.
5. Confirm. The member is removed from the space immediately and added to the ban list.

When you ban someone:

- Their membership of the space ends. If they were an active member, the space's member count drops by one.
- A ban record is kept for the space, so the ban holds even if their old membership row is later cleared.
- Any future attempt to join or request to join the space is refused with a message telling them they are banned.
- They can no longer take part in the space's posts: commenting, replying, reacting, sharing, saving and voting in a poll are all refused, and those buttons are not shown to them. Before 1.2.5 a banned member could still do these on an open space.
- On an open space they can still read what any visitor can read, and they can still report a post. A ban stops participation; it does not hide a public space.

> **Note:** The space owner cannot be banned. Transfer ownership first if you need to remove an owner from their own space.

### View the ban list

The Members tab in the space's settings has a "Banned members" section showing who is currently banned from that space, oldest ban first. Use this list to review past decisions and to find someone you want to unban.

### Unban a member

1. Open the space's settings and select the Members tab.
2. Scroll to "Banned members" and find the member you want to reinstate.
3. Choose **Unban**.

Unbanning removes the ban record, so a space ban is never a one-way door. The member can join or request to join the space again like anyone else. Unbanning does not automatically re-add them to the space; it just lifts the block, and they rejoin through the normal join flow.

## Setting it up (for owners)

Space bans need no configuration. Any owner or moderator of a space can ban, view bans, and unban for that space, and a site administrator can do the same for any space. Community moderators and admins can also ban a member from any space, and lift a space ban, from the member's row in **Community Admin > Members** (**Ban from a Space** and **Lift a Space ban**); this covers every space, secret ones included. They cannot ban a space owner from their own space or anyone at or above their own role, cannot lift a ban placed by someone above them, and every ban and unban is logged. There are no plugin settings to enable first. A space moderator cannot ban or remove a member who outranks them, such as a community admin or site administrator; those members show no ban or remove controls and the request is refused.

The one related space setting is the default notification preference for new members, which is covered in Space Notifications, not here.

## Good to know

- A banned member who tries to join or request to join is refused. They are not silently dropped; they see a clear "You are banned from this space" message.
- A ban affects one space only. It does not block, suspend, or restrict the member anywhere else on the site.
- The ban list shows up to 50 bans for performance, oldest first.
- Unbanning a member only restores their ability to join. It does not re-add them or restore their previous role; they come back in as a regular member if they choose to rejoin.
- Removing a member (without a ban) and banning a member are different. A plain removal lets the person rejoin right away; a ban keeps them out until you unban them.
- For broader, site-wide enforcement (warnings, suspensions across the whole community), see the site moderation tools, which are separate from per-space bans.

## Free vs Pro

Space bans, the per-space ban list, and unbanning are all included in the free plugin. There is no Pro upgrade required to ban a member from a space.

## What changed in 1.3.1

- **Site moderators can ban in any Space.** A moderator from Community Admin can ban or lift a ban in any Space, not only the ones they run. They cannot ban the Space owner, themselves, or a peer or anyone above them, and they cannot lift a ban placed by someone ranked above them. A stronger ban placed later takes over the earlier one and keeps its reason. Rosters drop a member the moment they are banned, suspended, shadow-banned or blocked.

## What changed in 1.3.0

- A ban can carry a **reason** of up to 500 characters. It is kept with the ban and shown in the Banned members list, wrapped and cut to three lines. The reason is also written to the moderation log, so it is still there after you lift the ban.
- Nobody can ban or remove themselves from a space (leave it instead), and the space owner can never be banned or removed.

## Related

- [Managing Space Members](04-managing-members.md) - removing a member versus banning them
- [Roles, Moderators, and Permissions](05-roles-and-moderators.md) - who can ban and unban
- [Moderating a Member](../moderation/03-user-moderation.md) - site-wide enforcement beyond one space
