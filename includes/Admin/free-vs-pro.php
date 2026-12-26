<?php
/**
 * What BuddyNext Pro adds: use cases, then every feature with its benefit. Pro has every row.
 *
 * Keep each line true to the docs in docs/website/.
 *
 * @package BuddyNext\Admin
 */

defined( 'ABSPATH' ) || exit;

return array(
	'pro'    => 'BuddyNext Pro',
	'intro'  => __( 'You have BuddyNext Free, a complete community. Pro adds paid memberships, email campaigns, live updates and analytics.', 'buddynext' ),
	'docs'   => 'https://buddynext.com/docs/',
	'uses'   => array(
		array( 'money', __( 'Earn from your community', 'buddynext' ), __( 'Sell membership plans and keep spaces and posts for paying members. Checkout runs on your own site.', 'buddynext' ) ),
		array( 'mail', __( 'Bring members back', 'buddynext' ), __( 'Send a campaign to everyone or to one group, and welcome new members with a series of emails.', 'buddynext' ) ),
		array( 'bell', __( 'Feel live', 'buddynext' ), __( 'New posts and messages appear without a refresh, and browser notifications reach members who left.', 'buddynext' ) ),
		array( 'chart', __( 'See what works', 'buddynext' ), __( 'Follow active members, growth and drop-off for the whole site and for each space.', 'buddynext' ) ),
		array( 'shield', __( 'Moderate a busy community', 'buddynext' ), __( 'Keyword and link rules act on their own, AI reviews reports, and you clear the queue in bulk.', 'buddynext' ) ),
		array( 'star', __( 'Make it your brand', 'buddynext' ), __( 'Remove our name, add your own reactions and member labels, and give each space its own look.', 'buddynext' ) ),
	),
	'groups' => array(
		array(
			__( 'Posts and feed', 'buddynext' ),
			array(
				array( __( 'Posts, polls, photos, comments and shares', 'buddynext' ), __( 'Everything members expect from a social feed.', 'buddynext' ), true ),
				array( __( 'Scheduled posts', 'buddynext' ), __( 'Write now and publish later.', 'buddynext' ), true ),
				array( __( 'One queue for every scheduled post', 'buddynext' ), __( 'See and change what goes out next, for all members.', 'buddynext' ), false ),
				array( __( 'Up to 3 pinned posts', 'buddynext' ), __( 'Keep more than one important post on top.', 'buddynext' ), false ),
				array( __( 'Custom reactions', 'buddynext' ), __( 'Up to 20 reactions that fit your community.', 'buddynext' ), false ),
				array( __( 'AI feed ranking', 'buddynext' ), __( 'Members see the posts that matter to them first.', 'buddynext' ), false ),
			),
		),
		array(
			__( 'Spaces and members', 'buddynext' ),
			array(
				array( __( 'Open, private and secret spaces', 'buddynext' ), __( 'A home for every group, public or hidden.', 'buddynext' ), true ),
				array( __( 'Profiles, member directory and search', 'buddynext' ), __( 'Members find each other and connect.', 'buddynext' ), true ),
				array( __( 'Space branding', 'buddynext' ), __( 'Each space gets its own look.', 'buddynext' ), false ),
				array( __( 'Advanced profile fields', 'buddynext' ), __( 'Collect dates, locations, numbers and multiple choices.', 'buddynext' ), false ),
				array( __( 'Member labels', 'buddynext' ), __( 'Mark verified members, experts and staff.', 'buddynext' ), false ),
				array( __( 'Saved searches and advanced filters', 'buddynext' ), __( 'Find the right members again in one click.', 'buddynext' ), false ),
			),
		),
		array(
			__( 'Memberships and payments', 'buddynext' ),
			array(
				array( __( 'Membership plans', 'buddynext' ), __( 'Charge monthly, yearly or once.', 'buddynext' ), false ),
				array( __( 'Members-only spaces and content', 'buddynext' ), __( 'Visitors see a preview and a way to join.', 'buddynext' ), false ),
				array( __( 'Stripe and PayPal payments', 'buddynext' ), __( 'Money goes straight to your own account.', 'buddynext' ), false ),
			),
		),
		array(
			__( 'Messages and email', 'buddynext' ),
			array(
				array( __( 'One-to-one messages', 'buddynext' ), __( 'Private chat, with the free MediaVerse plugin.', 'buddynext' ), true ),
				array( __( 'Notification bell and emails', 'buddynext' ), __( 'Nobody misses a mention, reply or invite.', 'buddynext' ), true ),
				array( __( 'Live feed and messages', 'buddynext' ), __( 'New activity appears as it happens.', 'buddynext' ), false ),
				array( __( 'Browser push notifications', 'buddynext' ), __( 'Reach members when your site is closed.', 'buddynext' ), false ),
				array( __( 'Email campaigns', 'buddynext' ), __( 'Write once and send to all members or one group.', 'buddynext' ), false ),
				array( __( 'Welcome email series', 'buddynext' ), __( 'Guide new members through their first days.', 'buddynext' ), false ),
			),
		),
		array(
			__( 'Safety', 'buddynext' ),
			array(
				array( __( 'Reports, warnings, suspensions and appeals', 'buddynext' ), __( 'A fair process from report to decision.', 'buddynext' ), true ),
				array( __( 'Automatic moderation rules', 'buddynext' ), __( 'Stop unwanted words and links before you see them.', 'buddynext' ), false ),
				array( __( 'AI moderation', 'buddynext' ), __( 'A second pair of eyes on the report queue.', 'buddynext' ), false ),
				array( __( 'Bulk actions', 'buddynext' ), __( 'Clear many reports at once.', 'buddynext' ), false ),
			),
		),
		array(
			__( 'Insights and connections', 'buddynext' ),
			array(
				array( __( 'Page blocks, REST API and 1 webhook', 'buddynext' ), __( 'Build pages and connect one outside service.', 'buddynext' ), true ),
				array( __( 'Site and space analytics', 'buddynext' ), __( 'See growth and activity, and export it to CSV.', 'buddynext' ), false ),
				array( __( 'Unlimited webhooks', 'buddynext' ), __( 'Connect as many outside services as you need.', 'buddynext' ), false ),
				array( __( 'White label', 'buddynext' ), __( 'Your name on every screen, not ours.', 'buddynext' ), false ),
			),
		),
	),
);
