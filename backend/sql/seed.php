<?php
declare(strict_types=1);

/**
 * Default seed data.
 *
 * Applied by scripts/install.php (idempotent) and editable afterwards in the
 * admin panel. Every feature flag and every setting is declared here so the
 * administrator sees a complete, self-documenting control surface from the
 * very first install.
 *
 * @return array<string,array<int,array<string,mixed>>>
 */

$flags = [
    // --- Accounts -----------------------------------------------------
    ['flag_key' => 'auth.registration',            'label' => 'Registration',                'description' => 'Allow new people to create an account.', 'category' => 'accounts', 'module' => 'auth', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 10],
    ['flag_key' => 'auth.registration_by_phone',   'label' => 'Sign up with phone number',    'description' => 'Offer phone number registration with a one-time code.', 'category' => 'accounts', 'module' => 'auth', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 11],
    ['flag_key' => 'auth.email_verification',      'label' => 'Email verification',           'description' => 'Require users to confirm their email address before using the app.', 'category' => 'accounts', 'module' => 'auth', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 12],
    ['flag_key' => 'auth.password_reset',          'label' => 'Password reset',               'description' => 'Allow password reset by email.', 'category' => 'accounts', 'module' => 'auth', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 13],
    ['flag_key' => 'auth.contact_discovery',       'label' => 'Find people by email',        'description' => 'Allow users to look up other accounts by email address.', 'category' => 'accounts', 'module' => 'auth', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 14],
    ['flag_key' => 'auth.two_factor_pin',          'label' => 'Transaction PIN',              'description' => 'Require a PIN before sending coins.', 'category' => 'accounts', 'module' => 'auth', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 15],

    // --- 1-on-1 chat ---------------------------------------------------
    ['flag_key' => 'chat.text',                    'label' => 'Text messages',                'description' => 'Send plain text messages.', 'category' => 'chat', 'module' => 'chat', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 20],
    ['flag_key' => 'chat.media',                   'label' => 'Photos and documents',         'description' => 'Send images and files.', 'category' => 'chat', 'module' => 'chat', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 21],
    ['flag_key' => 'chat.voice_notes',             'label' => 'Voice notes',                  'description' => 'Record and send voice messages.', 'category' => 'chat', 'module' => 'chat', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 22],
    ['flag_key' => 'chat.reactions',               'label' => 'Message reactions',            'description' => 'React to messages with emoji.', 'category' => 'chat', 'module' => 'chat', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 23],
    ['flag_key' => 'chat.replies',                 'label' => 'Reply to message',             'description' => 'Reply to a specific message.', 'category' => 'chat', 'module' => 'chat', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 24],
    ['flag_key' => 'chat.edit_delete',             'label' => 'Edit and delete messages',     'description' => 'Edit or delete your own messages.', 'category' => 'chat', 'module' => 'chat', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 25],
    ['flag_key' => 'chat.delete_for_everyone',     'label' => 'Delete for everyone',          'description' => 'Remove a message for all participants.', 'category' => 'chat', 'module' => 'chat', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 26],
    ['flag_key' => 'chat.read_receipts',           'label' => 'Read receipts',                'description' => 'Show sent / delivered / read ticks.', 'category' => 'chat', 'module' => 'chat', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 27],
    ['flag_key' => 'chat.typing_indicator',        'label' => 'Typing indicator',             'description' => 'Show when someone is typing.', 'category' => 'chat', 'module' => 'chat', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 28],
    ['flag_key' => 'chat.search',                  'label' => 'Search messages',              'description' => 'Search inside your conversations.', 'category' => 'chat', 'module' => 'chat', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 29],
    ['flag_key' => 'chat.starred',                 'label' => 'Starred messages',             'description' => 'Star important messages.', 'category' => 'chat', 'module' => 'chat', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 30],
    ['flag_key' => 'chat.pinned_chats',            'label' => 'Pinned chats',                 'description' => 'Pin conversations to the top of the list.', 'category' => 'chat', 'module' => 'chat', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 31],
    ['flag_key' => 'chat.archive',                 'label' => 'Archive chats',                'description' => 'Archive conversations you no longer need.', 'category' => 'chat', 'module' => 'chat', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 32],
    ['flag_key' => 'chat.mute',                    'label' => 'Mute conversations',           'description' => 'Silence notifications for a conversation.', 'category' => 'chat', 'module' => 'chat', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 33],
    ['flag_key' => 'chat.drafts',                  'label' => 'Drafts',                       'description' => 'Keep unsent text as a draft.', 'category' => 'chat', 'module' => 'chat', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 34],
    ['flag_key' => 'chat.scheduled_messages',      'label' => 'Scheduled messages',           'description' => 'Schedule a message to be sent later.', 'category' => 'chat', 'module' => 'chat', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 35],
    ['flag_key' => 'chat.link_previews',           'label' => 'Link previews',                'description' => 'Show a preview card for shared links.', 'category' => 'chat', 'module' => 'chat', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 36],
    ['flag_key' => 'chat.export_backup',           'label' => 'Chat export',                  'description' => 'Let users export their own conversation history.', 'category' => 'chat', 'module' => 'chat', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 37],
    ['flag_key' => 'chat.e2e',                     'label' => 'End-to-end encryption',        'description' => 'Encrypt 1-on-1 messages on the device before sending.', 'category' => 'chat', 'module' => 'chat', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 38],
    ['flag_key' => 'chat.trade_cards',             'label' => 'Coin trade cards',             'description' => 'Allow sending coin requests and transfers inside a chat.', 'category' => 'chat', 'module' => 'chat', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 39],

    // --- Groups --------------------------------------------------------
    ['flag_key' => 'groups.create',                'label' => 'Create groups',                'description' => 'Allow users to create group chats.', 'category' => 'groups', 'module' => 'groups', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 50],
    ['flag_key' => 'groups.invite',                'label' => 'Add group members',            'description' => 'Allow members to add others to a group.', 'category' => 'groups', 'module' => 'groups', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 51],
    ['flag_key' => 'groups.remove_members',        'label' => 'Remove group members',         'description' => 'Allow admins to remove or ban members.', 'category' => 'groups', 'module' => 'groups', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 52],
    ['flag_key' => 'groups.admin_roles',           'label' => 'Group admin roles',            'description' => 'Allow promoting members to admin or moderator.', 'category' => 'groups', 'module' => 'groups', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 53],
    ['flag_key' => 'groups.subgroups',             'label' => 'Breakout chats',               'description' => 'Allow sub-groups inside a group.', 'category' => 'groups', 'module' => 'groups', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 54],
    ['flag_key' => 'groups.podcasts',              'label' => 'Podcasts',                     'description' => 'Allow publishing audio episodes inside a group.', 'category' => 'groups', 'module' => 'groups', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 55],
    ['flag_key' => 'groups.media_library',         'label' => 'Group media library',          'description' => 'Shared media gallery inside a group.', 'category' => 'groups', 'module' => 'groups', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 56],
    ['flag_key' => 'groups.announcements',         'label' => 'Group announcements',          'description' => 'Pin an announcement to a group.', 'category' => 'groups', 'module' => 'groups', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 57],
    ['flag_key' => 'groups.premium_join',          'label' => 'Paid group membership',        'description' => 'Allow admins to charge coins to join a group.', 'category' => 'groups', 'module' => 'groups', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 58],
    ['flag_key' => 'groups.who_can_post',          'label' => 'Restrict who can post',        'description' => 'Let admins limit posting to members only.', 'category' => 'groups', 'module' => 'groups', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 59],

    // --- Broadcast ------------------------------------------------------
    ['flag_key' => 'broadcast.create',             'label' => 'Broadcast lists',              'description' => 'Send one message to many contacts at once.', 'category' => 'broadcast', 'module' => 'broadcast', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 60],
    ['flag_key' => 'broadcast.large_lists',        'label' => 'Large broadcasts',             'description' => 'Allow broadcasts above 100 recipients.', 'category' => 'broadcast', 'module' => 'broadcast', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 61],

    // --- Status ---------------------------------------------------------
    ['flag_key' => 'status.text',                  'label' => 'Text status',                 'description' => 'Post a text status that expires after 24 hours.', 'category' => 'status', 'module' => 'status', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 70],
    ['flag_key' => 'status.image',                 'label' => 'Image status',                'description' => 'Post photos as status.', 'category' => 'status', 'module' => 'status', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 71],
    ['flag_key' => 'status.video',                 'label' => 'Video status',                'description' => 'Post short videos as status.', 'category' => 'status', 'module' => 'status', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 72],
    ['flag_key' => 'status.gif',                   'label' => 'GIF status',                  'description' => 'Post animated GIFs as status.', 'category' => 'status', 'module' => 'status', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 725],
    ['flag_key' => 'status.voice',                 'label' => 'Voice status',                'description' => 'Post voice notes as status.', 'category' => 'status', 'module' => 'status', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 726],
    ['flag_key' => 'status.reactions',             'label' => 'Status reactions',            'description' => 'Allow emoji reactions on statuses.', 'category' => 'status', 'module' => 'status', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 727],
    ['flag_key' => 'status.replies',               'label' => 'Status replies',              'description' => 'Allow direct replies to statuses.', 'category' => 'status', 'module' => 'status', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 728],
    ['flag_key' => 'status.mentions',              'label' => 'Status mentions',             'description' => 'Allow mentioning users in statuses.', 'category' => 'status', 'module' => 'status', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 729],
    ['flag_key' => 'status.privacy',               'label' => 'Status privacy controls',     'description' => 'Allow granular status privacy (everyone, friends except, only share with).', 'category' => 'status', 'module' => 'status', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 730],
    ['flag_key' => 'status.view_list',             'label' => 'Status view list',            'description' => 'Show who viewed your status.', 'category' => 'status', 'module' => 'status', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 73],
    ['flag_key' => 'status.mute',                  'label' => 'Mute status',                 'description' => 'Hide a person\'s status from your feed.', 'category' => 'status', 'module' => 'status', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 74],

    // --- Feed -----------------------------------------------------------
    ['flag_key' => 'feed.posts',                   'label' => 'Feed posts',                  'description' => 'Publish posts to the feed.', 'category' => 'feed', 'module' => 'feed', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 80],
    ['flag_key' => 'feed.comments',                'label' => 'Comments',                    'description' => 'Comment on posts.', 'category' => 'feed', 'module' => 'feed', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 81],
    ['flag_key' => 'feed.reactions',               'label' => 'Post reactions',              'description' => 'Like and react to posts.', 'category' => 'feed', 'module' => 'feed', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 82],
    ['flag_key' => 'feed.share',                   'label' => 'Share posts',                 'description' => 'Share a post into a chat or your feed.', 'category' => 'feed', 'module' => 'feed', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 83],
    ['flag_key' => 'feed.public_posts',            'label' => 'Public posts',                'description' => 'Allow posts visible to everybody.', 'category' => 'feed', 'module' => 'feed', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 84],
    ['flag_key' => 'feed.friends_posts',           'label' => 'Friends-only posts',          'description' => 'Allow posts visible to contacts only.', 'category' => 'feed', 'module' => 'feed', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 85],
    ['flag_key' => 'feed.explore',                 'label' => 'Explore page',                'description' => 'Trending creators, categories and groups.', 'category' => 'feed', 'module' => 'feed', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 86],

    // --- Calls ----------------------------------------------------------
    ['flag_key' => 'calls.audio',                  'label' => 'Audio calls',                 'description' => '1-on-1 voice calls over WebRTC.', 'category' => 'calls', 'module' => 'calls', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 90],
    ['flag_key' => 'calls.video',                  'label' => 'Video calls',                 'description' => '1-on-1 video calls over WebRTC.', 'category' => 'calls', 'module' => 'calls', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 91],
    ['flag_key' => 'calls.screen_share',           'label' => 'Screen sharing',              'description' => 'Share your screen during a call.', 'category' => 'calls', 'module' => 'calls', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 92],
    ['flag_key' => 'calls.initiate',               'label' => 'Start calls',                 'description' => 'Allow a member to start a call.', 'category' => 'calls', 'module' => 'calls', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 93],
    ['flag_key' => 'calls.history',                'label' => 'Call history',                 'description' => 'Show the call log of the calls you took part in.', 'category' => 'calls', 'module' => 'calls', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 94],
    ['flag_key' => 'calls.device_switch',          'label' => 'Switch camera and microphone', 'description' => 'Choose a different camera or microphone during a call.', 'category' => 'calls', 'module' => 'calls', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 93],

    // --- Community Statuses ---------------------------------------------
    ['flag_key' => 'community_statuses.publish',   'label' => 'Publish community statuses', 'description' => 'Allow verified coordinators/groups/organizations to publish official statuses.', 'category' => 'status', 'module' => 'community_statuses', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 170],
    ['flag_key' => 'community_statuses.view',      'label' => 'View community statuses',   'description' => 'Allow users to see community statuses in their jurisdiction.', 'category' => 'status', 'module' => 'community_statuses', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 171],

    // --- Presence --------------------------------------------------------
    ['flag_key' => 'presence.status',              'label' => 'Online/offline status',       'description' => 'Show and see online, offline, away, do_not_disturb status.', 'category' => 'chat', 'module' => 'presence', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 172],
    ['flag_key' => 'presence.typing',              'label' => 'Typing indicator',            'description' => 'Show when someone is typing in a conversation.', 'category' => 'chat', 'module' => 'presence', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 173],
    ['flag_key' => 'presence.voice_recording',     'label' => 'Voice recording indicator',   'description' => 'Show when someone is recording a voice note.', 'category' => 'chat', 'module' => 'presence', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 174],

    // --- Privacy ----------------------------------------------------------
    ['flag_key' => 'privacy.settings',             'label' => 'Privacy settings',            'description' => 'Granular controls over last seen, profile photo, status, read receipts, who can message.', 'category' => 'safety', 'module' => 'privacy', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 175],

    // --- Emergency SOS ----------------------------------------------------
    ['flag_key' => 'emergency.sos',                'label' => 'Emergency SOS',               'description' => 'One-tap emergency SOS activation.', 'category' => 'safety', 'module' => 'emergency', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 180],
    ['flag_key' => 'emergency.volunteer',          'label' => 'Emergency Volunteer',         'description' => 'Allow users to register as emergency volunteer responders.', 'category' => 'safety', 'module' => 'emergency', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 181],
    ['flag_key' => 'emergency.dashboard',          'label' => 'Emergency Dashboard',         'description' => 'Coordinator dashboard for active emergencies.', 'category' => 'safety', 'module' => 'emergency', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 182],
    ['flag_key' => 'emergency.directory',           'label' => 'Emergency Directory',         'description' => 'The directory of the working numbers of the area: ambulances, hospitals, police, fire.', 'category' => 'safety', 'module' => 'emergency', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 183],

    // --- Wallet, coins, premium -----------------------------------------
    ['flag_key' => 'wallet.enabled',               'label' => 'Coins and wallet',            'description' => 'Master switch for the whole monetization system.', 'category' => 'money', 'module' => 'wallet', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 100],
    ['flag_key' => 'wallet.buy_coins',             'label' => 'Buy coins',                   'description' => 'Allow users to purchase coin packages.', 'category' => 'money', 'module' => 'wallet', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 101],
    ['flag_key' => 'wallet.transfers',             'label' => 'Coin transfers',              'description' => 'Allow users to trade coins privately with each other.', 'category' => 'money', 'module' => 'wallet', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 102],
    ['flag_key' => 'wallet.withdrawals',           'label' => 'Withdraw earnings',           'description' => 'Allow creators to request a payout.', 'category' => 'money', 'module' => 'wallet', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 103],
    ['flag_key' => 'wallet.tips',                  'label' => 'Tips',                        'description' => 'Allow sending tips to creators.', 'category' => 'money', 'module' => 'wallet', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 104],
    ['flag_key' => 'premium.content',              'label' => 'Premium content',             'description' => 'Allow creators to put a price on their content.', 'category' => 'money', 'module' => 'premium', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 105],
    ['flag_key' => 'premium.groups',               'label' => 'Premium groups',              'description' => 'Allow paid group membership.', 'category' => 'money', 'module' => 'premium', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 106],

    // --- Content origin & ownership -------------------------------------
    ['flag_key' => 'origin.tracking',              'label' => 'Origin tracking',             'description' => 'Track the first sender of shared files and text.', 'category' => 'ownership', 'module' => 'origin', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 110],
    ['flag_key' => 'origin.tracking_private',      'label' => 'Origin tracking in private chats', 'description' => 'Also fingerprint content shared in private conversations.', 'category' => 'ownership', 'module' => 'origin', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 111],
    ['flag_key' => 'origin.similarity_prompt',     'label' => 'Similar-text prompt',         'description' => 'Warn users when their text closely matches an existing text.', 'category' => 'ownership', 'module' => 'origin', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 112],
    ['flag_key' => 'origin.find_quote',            'label' => 'Find quote command',          'description' => 'Allow the /quote command to search existing texts.', 'category' => 'ownership', 'module' => 'origin', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 113],
    ['flag_key' => 'origin.disputes',              'label' => 'Ownership disputes',          'description' => 'Allow users to file an ownership claim.', 'category' => 'ownership', 'module' => 'origin', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 114],

    // --- Trust & safety -------------------------------------------------
    ['flag_key' => 'reports.enabled',              'label' => 'Report content',              'description' => 'Show the report action in menus.', 'category' => 'safety', 'module' => 'reports', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 120],
    ['flag_key' => 'reports.evidence',             'label' => 'Attach evidence',             'description' => 'Let reporters attach files to a report.', 'category' => 'safety', 'module' => 'reports', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 121],
    ['flag_key' => 'reports.block_at_once',        'label' => 'Block while reporting',       'description' => 'Offer to block the user straight after reporting.', 'category' => 'safety', 'module' => 'reports', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 122],
    ['flag_key' => 'safety.block_users',           'label' => 'Block users',                 'description' => 'Allow users to block each other.', 'category' => 'safety', 'module' => 'reports', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 123],

    // --- Contacts -------------------------------------------------------
    ['flag_key' => 'contacts.friends',      'label' => 'Friend requests',      'description' => 'Allow users to send and receive friend requests.',              'category' => 'contacts', 'module' => 'contacts',     'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 140],
    ['flag_key' => 'contacts.view_profile', 'label' => 'Public user profiles', 'description' => 'Allow viewing another user\'s public profile page.',           'category' => 'contacts', 'module' => 'contacts',     'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 141],

    // --- Verification ---------------------------------------------------
    ['flag_key' => 'verification.nin',      'label' => 'NIN Verification',     'description' => 'Allow users to submit their NIN for an automated verified badge.', 'category' => 'accounts', 'module' => 'verification', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 142],

    // --- RBAC / Jurisdiction --------------------------------------------
    ['flag_key' => 'rbac.enabled',            'label' => 'RBAC system',             'description' => 'Enable role-based access control and jurisdiction system.', 'category' => 'rbac', 'module' => 'rbac', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 150],
    ['flag_key' => 'rbac.roles.read',         'label' => 'Read roles',              'description' => 'View the list of roles.', 'category' => 'rbac', 'module' => 'rbac', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 151],
    ['flag_key' => 'rbac.roles.write',        'label' => 'Manage roles',            'description' => 'Create and edit roles.', 'category' => 'rbac', 'module' => 'rbac', 'value_type' => 'bool', 'default_value' => '0', 'mode' => 'on', 'sort_order' => 152],
    ['flag_key' => 'rbac.permissions.read',   'label' => 'Read permissions',        'description' => 'View the list of permissions.', 'category' => 'rbac', 'module' => 'rbac', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 153],
    ['flag_key' => 'rbac.permissions.write',  'label' => 'Manage permissions',      'description' => 'Create and assign permissions to roles.', 'category' => 'rbac', 'module' => 'rbac', 'value_type' => 'bool', 'default_value' => '0', 'mode' => 'on', 'sort_order' => 154],
    ['flag_key' => 'rbac.jurisdiction.read',  'label' => 'Read jurisdiction',       'description' => 'View states, LGAs and communities.', 'category' => 'rbac', 'module' => 'rbac', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 155],
    ['flag_key' => 'rbac.jurisdiction.write', 'label' => 'Manage jurisdiction',     'description' => 'Create states, LGAs, communities and assign users.', 'category' => 'rbac', 'module' => 'rbac', 'value_type' => 'bool', 'default_value' => '0', 'mode' => 'on', 'sort_order' => 156],
    ['flag_key' => 'rbac.user_roles.read',    'label' => 'Read user roles',         'description' => 'View role assignments for users.', 'category' => 'rbac', 'module' => 'rbac', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 157],
    ['flag_key' => 'rbac.user_roles.write',   'label' => 'Manage user roles',       'description' => 'Grant and revoke roles for users.', 'category' => 'rbac', 'module' => 'rbac', 'value_type' => 'bool', 'default_value' => '0', 'mode' => 'on', 'sort_order' => 158],
    ['flag_key' => 'rbac.sanctions.read',     'label' => 'Read sanctions',          'description' => 'View sanctions applied to users.', 'category' => 'rbac', 'module' => 'rbac', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 159],
    ['flag_key' => 'rbac.sanctions.write',    'label' => 'Apply sanctions',         'description' => 'Apply warnings, mutes, suspensions and bans.', 'category' => 'rbac', 'module' => 'rbac', 'value_type' => 'bool', 'default_value' => '0', 'mode' => 'on', 'sort_order' => 160],
    ['flag_key' => 'rbac.disputes.read',      'label' => 'Read disputes',           'description' => 'View user disputes.', 'category' => 'rbac', 'module' => 'rbac', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 161],
    ['flag_key' => 'rbac.disputes.write',     'label' => 'Manage disputes',         'description' => 'Review, resolve, reject and escalate disputes.', 'category' => 'rbac', 'module' => 'rbac', 'value_type' => 'bool', 'default_value' => '0', 'mode' => 'on', 'sort_order' => 162],
    ['flag_key' => 'rbac.my_permissions.read','label' => 'View own permissions',    'description' => 'View your own permissions.', 'category' => 'rbac', 'module' => 'rbac', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 163],
    ['flag_key' => 'rbac.my_jurisdiction.read','label' => 'View own jurisdiction',  'description' => 'View your own state/LGA/community.', 'category' => 'rbac', 'module' => 'rbac', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 164],
    ['flag_key' => 'rbac.users_in_jurisdiction.read', 'label' => 'List users in jurisdiction', 'description' => 'List users within your jurisdiction.', 'category' => 'rbac', 'module' => 'rbac', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 165],

    // --- Platform -------------------------------------------------------
    ['flag_key' => 'notifications.in_app',         'label' => 'In-app notifications',        'description' => 'Show the in-app notification centre.', 'category' => 'platform', 'module' => 'notifications', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 130],
    ['flag_key' => 'notifications.push',           'label' => 'Push notifications',          'description' => 'Deliver push notifications through FCM/APNs.', 'category' => 'platform', 'module' => 'notifications', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 131],
    ['flag_key' => 'pwa.enabled',                  'label' => 'Installable app (PWA)',       'description' => 'Ship a manifest and a service worker.', 'category' => 'platform', 'module' => 'pwa', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 132],
    ['flag_key' => 'help.enabled',                 'label' => 'Help centre',                 'description' => 'Show the searchable user guide.', 'category' => 'platform', 'module' => 'help', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 133],
    ['flag_key' => 'analytics.enabled',            'label' => 'Usage analytics',             'description' => 'Collect anonymous in-app usage counters.', 'category' => 'platform', 'module' => 'analytics', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 134],

    // --- Business profiles ------------------------------------------------
    ['flag_key' => 'business.enabled',            'label' => 'Business profiles',           'description' => 'Let verified users run a business profile.', 'category' => 'business', 'module' => 'business', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 182],
    ['flag_key' => 'business.profiles',           'label' => 'Shop-front details',          'description' => 'Edit the business name, tagline, logo, contact details and opening hours.', 'category' => 'business', 'module' => 'business', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 183],
    ['flag_key' => 'business.catalog',            'label' => 'Catalogue and portfolio',     'description' => 'Publish products, services and portfolio items.', 'category' => 'business', 'module' => 'business', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 184],
    ['flag_key' => 'business.records',            'label' => 'Business records',            'description' => 'Keep customers, staff, projects and appointments.', 'category' => 'business', 'module' => 'business', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 185],
    ['flag_key' => 'business.documents',          'label' => 'Invoices and receipts',       'description' => 'Raise invoices, receipts and quotes and download them as PDF.', 'category' => 'business', 'module' => 'business', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 186],
    ['flag_key' => 'business.pdf',                'label' => 'PDF documents',               'description' => 'Generate a PDF for every invoice and receipt.', 'category' => 'business', 'module' => 'business', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 187],
    ['flag_key' => 'business.public_page',        'label' => 'Public business page',        'description' => 'Publish a shareable page that behaves like a small website.', 'category' => 'business', 'module' => 'business', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 188],
    ['flag_key' => 'business.extra_profiles',     'label' => 'Extra business profiles',     'description' => 'Let an administrator sell additional business profiles for coins.', 'category' => 'business', 'module' => 'business', 'value_type' => 'bool', 'default_value' => '0', 'mode' => 'on', 'sort_order' => 189],
    ['flag_key' => 'business.require_verified',   'label' => 'Verified users only',         'description' => 'Only a verified account may open a business profile.', 'category' => 'business', 'module' => 'business', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 190],

    // --- Advertising and monetization --------------------------------------
    ['flag_key' => 'ads.enabled',                 'label' => 'Advertising',                 'description' => 'Switch on the advertising engine. Off until an administrator decides to sell inventory.', 'category' => 'monetization', 'module' => 'ads', 'value_type' => 'bool', 'default_value' => '0', 'mode' => 'off', 'sort_order' => 200],
    ['flag_key' => 'ads.self_serve',              'label' => 'Self-serve ad buying',        'description' => 'Let verified users buy an ad placement with coins.', 'category' => 'monetization', 'module' => 'ads', 'value_type' => 'bool', 'default_value' => '0', 'mode' => 'on', 'sort_order' => 201],
    ['flag_key' => 'ads.impression_pricing',      'label' => 'Price per impression',         'description' => 'Sell inventory by the thousand impressions.', 'category' => 'monetization', 'module' => 'ads', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 202],
    ['flag_key' => 'ads.reach_pricing',           'label' => 'Price per person reached',    'description' => 'Sell inventory by the distinct person who saw the ad.', 'category' => 'monetization', 'module' => 'ads', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 203],
    ['flag_key' => 'ads.flat_pricing',            'label' => 'Fixed price placements',      'description' => 'Sell a placement for a fixed fee.', 'category' => 'monetization', 'module' => 'ads', 'value_type' => 'bool', 'default_value' => '0', 'mode' => 'on', 'sort_order' => 204],
    ['flag_key' => 'ads.clicks',                  'label' => 'Count ad clicks',             'description' => 'Record a click every time somebody opens an ad.', 'category' => 'monetization', 'module' => 'ads', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 205],
    ['flag_key' => 'ads.external_networks',       'label' => 'External ad networks',        'description' => 'Allow an external network to fill a placement.', 'category' => 'monetization', 'module' => 'ads', 'value_type' => 'bool', 'default_value' => '0', 'mode' => 'on', 'sort_order' => 206],
    ['flag_key' => 'ads.google_integration',      'label' => 'Google ad integration',       'description' => 'Enable the Google publisher tag and Google measurement transports.', 'category' => 'monetization', 'module' => 'ads', 'value_type' => 'bool', 'default_value' => '0', 'mode' => 'on', 'sort_order' => 207],
    ['flag_key' => 'ads.conversion_tracking',     'label' => 'Conversion tracking',         'description' => 'Record conversions and hand them back to the ad network.', 'category' => 'monetization', 'module' => 'ads', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 208],
    ['flag_key' => 'ads.admin_placement',         'label' => 'Administrator ad placement',  'description' => 'Let an administrator place a campaign directly without payment.', 'category' => 'monetization', 'module' => 'ads', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 209],
    ['flag_key' => 'ads.review_required',         'label' => 'Review before going live',    'description' => 'A campaign is only shown after an administrator approves it.', 'category' => 'monetization', 'module' => 'ads', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 210],

    // --- Community governance ----------------------------------------------
    ['flag_key' => 'governance.enabled',          'label' => 'Community governance',        'description' => 'Switch on elections for community leaders. Off until an administrator activates it.', 'category' => 'governance', 'module' => 'governance', 'value_type' => 'bool', 'default_value' => '0', 'mode' => 'off', 'sort_order' => 220],
    ['flag_key' => 'governance.nominations',      'label' => 'Candidate nominations',       'description' => 'Let members stand for a position.', 'category' => 'governance', 'module' => 'governance', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 221],
    ['flag_key' => 'governance.voting',           'label' => 'Voting',                      'description' => 'Open the ballot and record the votes.', 'category' => 'governance', 'module' => 'governance', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 222],
    ['flag_key' => 'governance.live_results',     'label' => 'Live results',                'description' => 'Show the running tally while the ballot is open.', 'category' => 'governance', 'module' => 'governance', 'value_type' => 'bool', 'default_value' => '0', 'mode' => 'on', 'sort_order' => 223],
    ['flag_key' => 'governance.publish_results',  'label' => 'Publish results',             'description' => 'Let an administrator publish the outcome and announce it.', 'category' => 'governance', 'module' => 'governance', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 224],
    ['flag_key' => 'governance.announcements',    'label' => 'Election announcements',      'description' => 'Announce the schedule and the outcome to the community.', 'category' => 'governance', 'module' => 'governance', 'value_type' => 'bool', 'default_value' => '1', 'mode' => 'on', 'sort_order' => 225],
];

$settings = [
    // --- Security ------------------------------------------------------
    ['setting_key' => 'security.access_token_ttl',      'label' => 'Access token lifetime',        'description' => 'How long an access token stays valid, in seconds.', 'category' => 'security', 'value_type' => 'int', 'default_value' => '7200', 'value' => '7200', 'min_value' => '300', 'max_value' => '86400'],
    ['setting_key' => 'security.refresh_token_ttl_days','label' => 'Refresh token lifetime',      'description' => 'How long a refresh token stays valid, in days.', 'category' => 'security', 'value_type' => 'int', 'default_value' => '30', 'value' => '30', 'min_value' => '1', 'max_value' => '365'],
    ['setting_key' => 'security.max_login_attempts',    'label' => 'Failed logins before lockout','description' => 'Number of failed sign-in attempts before the account is locked.', 'category' => 'security', 'value_type' => 'int', 'default_value' => '5', 'value' => '5', 'min_value' => '3', 'max_value' => '20'],
    ['setting_key' => 'security.password_min_length',  'label' => 'Minimum password length',      'description' => 'Shortest accepted password.', 'category' => 'security', 'value_type' => 'int', 'default_value' => '8', 'value' => '8', 'min_value' => '6', 'max_value' => '64'],
    ['setting_key' => 'security.force_https',          'label' => 'Force HTTPS',                  'description' => 'Redirect every request to HTTPS.', 'category' => 'security', 'value_type' => 'bool', 'default_value' => '1', 'value' => '1'],
    ['setting_key' => 'security.maintenance_mode',    'label' => 'Maintenance mode',             'description' => 'Shows a maintenance screen to every non-admin.', 'category' => 'security', 'value_type' => 'bool', 'default_value' => '0', 'value' => '0'],

    // --- Media ----------------------------------------------------------
    ['setting_key' => 'media.max_image_mb',            'label' => 'Max image size (MB)',          'description' => 'Largest accepted image upload.', 'category' => 'media', 'value_type' => 'int', 'default_value' => '5', 'value' => '5', 'min_value' => '1', 'max_value' => '25'],
    ['setting_key' => 'media.max_video_mb',            'label' => 'Max video size (MB)',          'description' => 'Largest accepted video upload.', 'category' => 'media', 'value_type' => 'int', 'default_value' => '50', 'value' => '50', 'min_value' => '5', 'max_value' => '500'],
    ['setting_key' => 'media.max_audio_mb',            'label' => 'Max audio size (MB)',          'description' => 'Largest accepted audio upload.', 'category' => 'media', 'value_type' => 'int', 'default_value' => '20', 'value' => '20', 'min_value' => '1', 'max_value' => '100'],
    ['setting_key' => 'media.max_file_mb',             'label' => 'Max document size (MB)',       'description' => 'Largest accepted document upload.', 'category' => 'media', 'value_type' => 'int', 'default_value' => '25', 'value' => '25', 'min_value' => '1', 'max_value' => '200'],
    ['setting_key' => 'media.storage_quota_mb',        'label' => 'Storage quota per user (MB)',  'description' => 'Total media a single account may store.', 'category' => 'media', 'value_type' => 'int', 'default_value' => '500', 'value' => '500', 'min_value' => '10', 'max_value' => '100000'],
    ['setting_key' => 'media.thumbnail_width',         'label' => 'Thumbnail width (px)',         'description' => 'Width of generated thumbnails.', 'category' => 'media', 'value_type' => 'int', 'default_value' => '320', 'value' => '320', 'min_value' => '64', 'max_value' => '1024'],
    ['setting_key' => 'media.compress_quality',        'label' => 'JPEG quality',                 'description' => 'Quality used when re-encoding images (1-100).', 'category' => 'media', 'value_type' => 'int', 'default_value' => '82', 'value' => '82', 'min_value' => '40', 'max_value' => '100'],

    // --- Chat -----------------------------------------------------------
    ['setting_key' => 'chat.max_message_length',       'label' => 'Max message length',           'description' => 'Characters allowed in one message.', 'category' => 'chat', 'value_type' => 'int', 'default_value' => '4096', 'value' => '4096', 'min_value' => '100', 'max_value' => '32768'],
    ['setting_key' => 'chat.max_group_size',           'label' => 'Max group members',            'description' => 'Members allowed in one group.', 'category' => 'chat', 'value_type' => 'int', 'default_value' => '500', 'value' => '500', 'min_value' => '2', 'max_value' => '10000'],
    ['setting_key' => 'chat.max_broadcast_recipients', 'label' => 'Max broadcast recipients',     'description' => 'Contacts that may receive one broadcast.', 'category' => 'chat', 'value_type' => 'int', 'default_value' => '500', 'value' => '500', 'min_value' => '1', 'max_value' => '5000'],
    ['setting_key' => 'chat.history_page_size',        'label' => 'Messages per page',            'description' => 'Messages returned by one polling request.', 'category' => 'chat', 'value_type' => 'int', 'default_value' => '50', 'value' => '50', 'min_value' => '10', 'max_value' => '200'],
    ['setting_key' => 'chat.poll_interval_ms',         'label' => 'Polling interval (ms)',        'description' => 'How often the client polls for new messages.', 'category' => 'chat', 'value_type' => 'int', 'default_value' => '2000', 'value' => '2000', 'min_value' => '500', 'max_value' => '30000'],
    ['setting_key' => 'chat.status_expire_hours',      'label' => 'Status lifetime (hours)',      'description' => 'How long a status stays visible.', 'category' => 'chat', 'value_type' => 'int', 'default_value' => '24', 'value' => '24', 'min_value' => '1', 'max_value' => '168'],

    // --- Community Statuses ---------------------------------------------
    ['setting_key' => 'community_status.expire_hours',      'label' => 'Community status lifetime (hours)',  'description' => 'How long a community status stays visible.', 'category' => 'community_statuses', 'value_type' => 'int', 'default_value' => '24', 'value' => '24', 'min_value' => '1', 'max_value' => '720'],

    // --- Presence ---------------------------------------------------------
    ['setting_key' => 'presence.away_after_seconds',      'label' => 'Away after (seconds)',     'description' => 'Seconds of inactivity before an online user is shown as away.', 'category' => 'presence', 'value_type' => 'int', 'default_value' => '300', 'value' => '300', 'min_value' => '60', 'max_value' => '3600'],

    // --- Emergency SOS ----------------------------------------------------
    ['setting_key' => 'emergency.default_expiry_hours',   'label' => 'Emergency expiry (hours)', 'description' => 'How long an emergency session stays active.', 'category' => 'emergency', 'value_type' => 'int', 'default_value' => '1', 'value' => '1', 'min_value' => '1', 'max_value' => '72'],
    ['setting_key' => 'emergency.escalation_level_1',     'label' => 'Escalation level 1 (sec)', 'description' => 'Seconds before escalation level 1.', 'category' => 'emergency', 'value_type' => 'int', 'default_value' => '30', 'value' => '30', 'min_value' => '10', 'max_value' => '300'],
    ['setting_key' => 'emergency.escalation_level_2',     'label' => 'Escalation level 2 (sec)', 'description' => 'Seconds before escalation level 2.', 'category' => 'emergency', 'value_type' => 'int', 'default_value' => '60', 'value' => '60', 'min_value' => '10', 'max_value' => '600'],
    ['setting_key' => 'emergency.escalation_level_3',     'label' => 'Escalation level 3 (sec)', 'description' => 'Seconds before escalation level 3.', 'category' => 'emergency', 'value_type' => 'int', 'default_value' => '90', 'value' => '90', 'min_value' => '10', 'max_value' => '900'],
    ['setting_key' => 'emergency.escalation_level_4',     'label' => 'Escalation level 4 (sec)', 'description' => 'Seconds before escalation level 4.', 'category' => 'emergency', 'value_type' => 'int', 'default_value' => '120', 'value' => '120', 'min_value' => '10', 'max_value' => '1200'],
    ['setting_key' => 'emergency.default_alert_mode',    'label' => 'Default alert mode',         'description' => 'The mode of an alert when the person does not choose one: audio, text, audio_text or silent.', 'category' => 'emergency', 'value_type' => 'string', 'default_value' => 'audio_text', 'value' => 'audio_text'],
    ['setting_key' => 'emergency.responder_radius_km',   'label' => 'First radius (km)',          'description' => 'How far the nearby responders are searched first.', 'category' => 'emergency', 'value_type' => 'int', 'default_value' => '1', 'value' => '1', 'min_value' => '1', 'max_value' => '50'],
    ['setting_key' => 'emergency.responder_radius_km_2', 'label' => 'Second radius (km)',         'description' => 'How far the search widens when nobody answers.', 'category' => 'emergency', 'value_type' => 'int', 'default_value' => '3', 'value' => '3', 'min_value' => '1', 'max_value' => '50'],
    ['setting_key' => 'emergency.responder_radius_km_3', 'label' => 'Third radius (km)',          'description' => 'The last radius of the search.', 'category' => 'emergency', 'value_type' => 'int', 'default_value' => '5', 'value' => '5', 'min_value' => '1', 'max_value' => '50'],
    ['setting_key' => 'emergency.directory_enabled',     'label' => 'Emergency directory',         'description' => 'Show the directory of the working numbers of the area.', 'category' => 'emergency', 'value_type' => 'bool', 'default_value' => '1', 'value' => '1'],
    ['setting_key' => 'emergency.web_push_enabled',     'label' => 'Web push for alerts',         'description' => 'Try to reach the browser of the recipients with a web push.', 'category' => 'emergency', 'value_type' => 'bool', 'default_value' => '1', 'value' => '1'],

    // --- Wallet & coins --------------------------------------------------
    ['setting_key' => 'wallet.coin_subunits',          'label' => 'Coin sub-units',               'description' => 'How many internal units make one coin (1 coin = 100 units).', 'category' => 'money', 'value_type' => 'int', 'default_value' => '100', 'value' => '100', 'min_value' => '1', 'max_value' => '1000000'],
    ['setting_key' => 'wallet.welcome_bonus_units',   'label' => 'Welcome bonus',                'description' => 'The coins a new account receives. Zero gives nothing.', 'category' => 'money', 'value_type' => 'int', 'default_value' => '0', 'value' => '0', 'min_value' => '0', 'max_value' => '1000000'],
    ['setting_key' => 'safety.escalation_threshold',  'label' => 'Escalation threshold',         'description' => 'How many reports of one kind raise the case to the safety team.', 'category' => 'safety', 'value_type' => 'int', 'default_value' => '3', 'value' => '3', 'min_value' => '1', 'max_value' => '100'],
    ['setting_key' => 'safety.escalation_window_hours', 'label' => 'Escalation window',          'description' => 'How many hours the reports of one kind are counted together.', 'category' => 'safety', 'value_type' => 'int', 'default_value' => '24', 'value' => '24', 'min_value' => '1', 'max_value' => '720'],
    ['setting_key' => 'verification.mock_enabled',    'label' => 'Mock verification',           'description' => 'Answer the identity check with the built-in mock provider. Turn it off in production.', 'category' => 'verification', 'value_type' => 'bool', 'default_value' => '1', 'value' => '1'],
    ['setting_key' => 'wallet.platform_commission_percent', 'label' => 'Platform commission %',  'description' => 'Default share of every sale kept by the platform.', 'category' => 'money', 'value_type' => 'float', 'default_value' => '20', 'value' => '20', 'min_value' => '0', 'max_value' => '90'],
    ['setting_key' => 'wallet.commission_min_units',   'label' => 'Minimum commission (units)',   'description' => 'Smallest commission that may be charged on a sale.', 'category' => 'money', 'value_type' => 'int', 'default_value' => '0', 'value' => '0', 'min_value' => '0', 'max_value' => '100000'],
    ['setting_key' => 'wallet.referral_percent',       'label' => 'Referral commission %',        'description' => 'Share of a sale paid to the referrer.', 'category' => 'money', 'value_type' => 'float', 'default_value' => '5', 'value' => '5', 'min_value' => '0', 'max_value' => '50'],
    ['setting_key' => 'wallet.referral_duration_days', 'label' => 'Referral window (days)',       'description' => 'How long after signup a referral keeps earning.', 'category' => 'money', 'value_type' => 'int', 'default_value' => '365', 'value' => '365', 'min_value' => '1', 'max_value' => '3650'],
    ['setting_key' => 'wallet.referral_max_purchases', 'label' => 'Referral earnings cap',        'description' => 'Maximum number of purchases a referral pays out for (0 = unlimited).', 'category' => 'money', 'value_type' => 'int', 'default_value' => '0', 'value' => '0', 'min_value' => '0', 'max_value' => '1000'],
    ['setting_key' => 'wallet.min_transfer_units',     'label' => 'Minimum transfer (units)',     'description' => 'Smallest coin transfer allowed between users.', 'category' => 'money', 'value_type' => 'int', 'default_value' => '100', 'value' => '100', 'min_value' => '1', 'max_value' => '10000000'],
    ['setting_key' => 'wallet.max_transfer_daily_units', 'label' => 'Daily transfer cap (units)', 'description' => 'Maximum a user may transfer in one day.', 'category' => 'money', 'value_type' => 'int', 'default_value' => '1000000', 'value' => '1000000', 'min_value' => '1', 'max_value' => '100000000'],
    ['setting_key' => 'wallet.transfer_fee_percent',   'label' => 'Transfer fee %',               'description' => 'Fee taken on a peer-to-peer coin transfer.', 'category' => 'money', 'value_type' => 'float', 'default_value' => '2', 'value' => '2', 'min_value' => '0', 'max_value' => '50'],
    ['setting_key' => 'wallet.trade_min_account_age_days', 'label' => 'Minimum account age for trading', 'description' => 'New accounts must be this old before they can trade coins.', 'category' => 'money', 'value_type' => 'int', 'default_value' => '7', 'value' => '7', 'min_value' => '0', 'max_value' => '365'],
    ['setting_key' => 'wallet.min_withdrawal_units',   'label' => 'Minimum payout (units)',       'description' => 'Smallest withdrawal a creator may request.', 'category' => 'money', 'value_type' => 'int', 'default_value' => '10000', 'value' => '10000', 'min_value' => '1', 'max_value' => '100000000'],
    ['setting_key' => 'wallet.withdrawal_fee_percent', 'label' => 'Payout fee %',                 'description' => 'Fee withheld from a payout.', 'category' => 'money', 'value_type' => 'float', 'default_value' => '5', 'value' => '5', 'min_value' => '0', 'max_value' => '50'],
    ['setting_key' => 'wallet.coin_name',              'label' => 'Coin name',                   'description' => 'Name shown next to coin amounts.', 'category' => 'money', 'value_type' => 'string', 'default_value' => 'Coin', 'value' => 'Coin'],

    // --- Advertising and feed monetization ------------------------------
    ['setting_key' => 'ads.enabled',                   'label' => 'Feed advertising',            'description' => 'Show configured advertising slots in the feed.', 'category' => 'monetization', 'value_type' => 'bool', 'default_value' => '0', 'value' => '0'],
    ['setting_key' => 'ads.provider',                  'label' => 'Advertising provider',         'description' => 'manual, adsense, or custom. Provider credentials are stored separately.', 'category' => 'monetization', 'value_type' => 'string', 'default_value' => 'manual', 'value' => 'manual'],
    ['setting_key' => 'ads.client_id',                 'label' => 'Advertising client id',        'description' => 'Public client id for the selected advertising provider.', 'category' => 'monetization', 'value_type' => 'string', 'default_value' => '', 'value' => ''],
    ['setting_key' => 'ads.slot_feed',                 'label' => 'Feed ad slot',                 'description' => 'Public slot id used for feed placements.', 'category' => 'monetization', 'value_type' => 'string', 'default_value' => '', 'value' => ''],
    ['setting_key' => 'ads.manual_html',               'label' => 'Manual feed ad',               'description' => 'HTML or text for a manually managed feed ad. Keep scripts on trusted providers only.', 'category' => 'monetization', 'value_type' => 'string', 'default_value' => '', 'value' => ''],
    ['setting_key' => 'feed.monetization_visibility',  'label' => 'Feed visibility policy',      'description' => 'all keeps normal visibility; public_only limits the monetized feed to public posts.', 'category' => 'monetization', 'value_type' => 'string', 'default_value' => 'all', 'value' => 'all'],

    // --- Content origin --------------------------------------------------
    ['setting_key' => 'origin.similarity_threshold',   'label' => 'Similarity threshold',        'description' => 'Similarity above which a user is asked to rephrase or quote (0-1).', 'category' => 'ownership', 'value_type' => 'float', 'default_value' => '0.75', 'value' => '0.75', 'min_value' => '0.4', 'max_value' => '1'],
    ['setting_key' => 'origin.quote_prompt_min_chars', 'label' => 'Quote prompt minimum length', 'description' => 'Texts shorter than this never trigger the similarity prompt.', 'category' => 'ownership', 'value_type' => 'int', 'default_value' => '160', 'value' => '160', 'min_value' => '0', 'max_value' => '1000'],
    ['setting_key' => 'origin.max_quote_results',      'label' => 'Quote search results',        'description' => 'How many matches /quote returns.', 'category' => 'ownership', 'value_type' => 'int', 'default_value' => '10', 'value' => '10', 'min_value' => '1', 'max_value' => '50'],

    // --- Legal & support --------------------------------------------------
    ['setting_key' => 'legal.terms_version',           'label' => 'Terms version',               'description' => 'Version of the Terms users must accept.', 'category' => 'legal', 'value_type' => 'int', 'default_value' => '1', 'value' => '1', 'min_value' => '1', 'max_value' => '999'],
    ['setting_key' => 'legal.require_acceptance',      'label' => 'Require terms acceptance',    'description' => 'Block the app until the current terms are accepted.', 'category' => 'legal', 'value_type' => 'bool', 'default_value' => '1', 'value' => '1'],
    ['setting_key' => 'legal.support_email',           'label' => 'Support email',               'description' => 'Address shown in the help centre and legal pages.', 'category' => 'legal', 'value_type' => 'string', 'default_value' => 'support@example.com', 'value' => 'support@example.com'],
    ['setting_key' => 'legal.encryption_notice',       'label' => 'Encryption notice',           'description' => 'Plain-language explanation shown when the shield icon is tapped.', 'category' => 'legal', 'value_type' => 'string', 'default_value' => 'Your 1-on-1 chats are end-to-end encrypted: once both devices have an encryption key, the text is encrypted on your device before it leaves it, so only you and the person you are talking to can read it. Our server stores unreadable ciphertext and never sees the text. Until your contact has published a key, the chat header says "Encryption not set up yet" and the messages travel protected by HTTPS only. Group chats, the feed, status posts and payments are not end-to-end encrypted - they are protected in transit by HTTPS only.', 'value' => 'Your 1-on-1 chats are end-to-end encrypted: once both devices have an encryption key, the text is encrypted on your device before it leaves it, so only you and the person you are talking to can read it. Our server stores unreadable ciphertext and never sees the text. Until your contact has published a key, the chat header says "Encryption not set up yet" and the messages travel protected by HTTPS only. Group chats, the feed, status posts and payments are not end-to-end encrypted - they are protected in transit by HTTPS only.'],

    // --- Platform ---------------------------------------------------------
    ['setting_key' => 'app.maintenance_message',       'label' => 'Maintenance message',         'description' => 'Shown while maintenance mode is on.', 'category' => 'platform', 'value_type' => 'string', 'default_value' => 'We are doing some maintenance and will be back shortly.', 'value' => 'We are doing some maintenance and will be back shortly.'],
    ['setting_key' => 'app.announcement_banner',       'label' => 'Announcement banner',         'description' => 'Banner shown at the top of the app.', 'category' => 'platform', 'value_type' => 'string', 'default_value' => '', 'value' => ''],
    ['setting_key' => 'app.data_saver_default',        'label' => 'Data saver by default',       'description' => 'Enable data saver for new accounts.', 'category' => 'platform', 'value_type' => 'bool', 'default_value' => '0', 'value' => '0'],
    ['setting_key' => 'analytics.retention_days',      'label' => 'Analytics retention (days)',  'description' => 'How long daily aggregates are kept.', 'category' => 'platform', 'value_type' => 'int', 'default_value' => '400', 'value' => '400', 'min_value' => '30', 'max_value' => '3650'],

    // --- Identity verification -------------------------------------------
    ['setting_key' => 'verification.default_provider', 'label' => 'Default verification provider', 'description' => 'Provider used when the user does not choose one (mock | prembly | dojah | verifyme | smile_identity | nimc).', 'category' => 'verification', 'value_type' => 'string', 'default_value' => 'mock', 'value' => 'mock'],
    ['setting_key' => 'verification.mock_auto_verify', 'label' => 'Mock provider auto-verifies',   'description' => 'Development / test only: the mock provider verifies every submission without calling an external API.', 'category' => 'verification', 'value_type' => 'bool', 'default_value' => '1', 'value' => '1'],

    // --- Business profiles -------------------------------------------------
    ['setting_key' => 'business.max_free_profiles',      'label' => 'Free business profiles',     'description' => 'Business profiles a verified user may open without paying.', 'category' => 'business', 'value_type' => 'int', 'default_value' => '1', 'value' => '1', 'min_value' => '0', 'max_value' => '5'],
    ['setting_key' => 'business.max_profiles_per_user',  'label' => 'Maximum business profiles',  'description' => 'Hard cap on the number of business profiles one account may hold.', 'category' => 'business', 'value_type' => 'int', 'default_value' => '3', 'value' => '3', 'min_value' => '1', 'max_value' => '20'],
    ['setting_key' => 'business.extra_profile_price_units','label' => 'Price of an extra profile','description' => 'What an extra business profile costs, in coin units.', 'category' => 'business', 'value_type' => 'int', 'default_value' => '5000', 'value' => '5000', 'min_value' => '0', 'max_value' => '10000000'],
    ['setting_key' => 'business.currency',               'label' => 'Business currency',         'description' => 'Currency printed on invoices and receipts.', 'category' => 'business', 'value_type' => 'string', 'default_value' => 'NGN', 'value' => 'NGN'],
    ['setting_key' => 'business.currency_subunits',      'label' => 'Currency minor units',       'description' => 'How many minor units make one currency unit. 100 means kobo for Naira.', 'category' => 'business', 'value_type' => 'int', 'default_value' => '100', 'value' => '100', 'min_value' => '1', 'max_value' => '1000'],
    ['setting_key' => 'business.receipt_prefix',          'label' => 'Receipt number prefix',   'description' => 'Prefix of the sequential receipt numbers. It differs from the invoice prefix so that a receipt can never take the number of an invoice.', 'category' => 'business', 'value_type' => 'string', 'default_value' => 'RCP', 'value' => 'RCP'],
    ['setting_key' => 'business.quote_prefix',            'label' => 'Quote number prefix',     'description' => 'Prefix of the sequential quote numbers.', 'category' => 'business', 'value_type' => 'string', 'default_value' => 'QTE', 'value' => 'QTE'],
    ['setting_key' => 'business.tax_label',              'label' => 'Tax label',                 'description' => 'Label printed for the tax line, for example VAT.', 'category' => 'business', 'value_type' => 'string', 'default_value' => 'VAT', 'value' => 'VAT'],
    ['setting_key' => 'business.default_tax_percent',    'label' => 'Default tax rate (%)',      'description' => 'Tax rate suggested on a new taxable document.', 'category' => 'business', 'value_type' => 'float', 'default_value' => '7.5', 'value' => '7.5', 'min_value' => '0', 'max_value' => '100'],
    ['setting_key' => 'business.document_prefix',        'label' => 'Document number prefix',    'description' => 'Prefix of the sequential invoice and receipt numbers.', 'category' => 'business', 'value_type' => 'string', 'default_value' => 'INV', 'value' => 'INV'],

    // --- Advertising --------------------------------------------------------
    ['setting_key' => 'ads.default_cpm_units',           'label' => 'Default price per 1000 impressions', 'description' => 'Starting rate card for a new placement, in coin units.', 'category' => 'monetization', 'value_type' => 'int', 'default_value' => '100', 'value' => '100', 'min_value' => '0', 'max_value' => '10000000'],
    ['setting_key' => 'ads.default_cpp_units',           'label' => 'Default price per person reached', 'description' => 'Starting reach rate for a new placement, in coin units.', 'category' => 'monetization', 'value_type' => 'int', 'default_value' => '50', 'value' => '50', 'min_value' => '0', 'max_value' => '10000000'],
    ['setting_key' => 'ads.frequency_cap_per_day',       'label' => 'Ad frequency cap per day',  'description' => 'How often one person may see the same campaign in a day.', 'category' => 'monetization', 'value_type' => 'int', 'default_value' => '3', 'value' => '3', 'min_value' => '1', 'max_value' => '50'],
    ['setting_key' => 'ads.min_view_seconds',            'label' => 'Seconds before an ad counts as seen', 'description' => 'How long an ad must stay in view before it is counted as viewable.', 'category' => 'monetization', 'value_type' => 'int', 'default_value' => '1', 'value' => '1', 'min_value' => '1', 'max_value' => '10'],
    ['setting_key' => 'ads.settlement_interval_minutes', 'label' => 'Settlement interval (minutes)', 'description' => 'How often the ads escrow is settled into platform revenue.', 'category' => 'monetization', 'value_type' => 'int', 'default_value' => '5', 'value' => '5', 'min_value' => '1', 'max_value' => '1440'],
    ['setting_key' => 'ads.min_budget_units',            'label' => 'Smallest campaign budget',  'description' => 'Smallest budget a buyer may commit, in coin units.', 'category' => 'monetization', 'value_type' => 'int', 'default_value' => '100', 'value' => '100', 'min_value' => '1', 'max_value' => '10000000'],
    ['setting_key' => 'ads.max_budget_units',            'label' => 'Largest campaign budget',   'description' => 'Largest budget a buyer may commit, in coin units.', 'category' => 'monetization', 'value_type' => 'int', 'default_value' => '1000000', 'value' => '1000000', 'min_value' => '1', 'max_value' => '100000000'],
    ['setting_key' => 'ads.require_verified',            'label' => 'Only verified buyers',      'description' => 'Only a verified account may buy an ad placement.', 'category' => 'monetization', 'value_type' => 'bool', 'default_value' => '1', 'value' => '1'],
    ['setting_key' => 'ads.daily_impression_cap',        'label' => 'Daily impression cap',      'description' => 'How many impressions the whole platform may serve in a day. 0 means no cap.', 'category' => 'monetization', 'value_type' => 'int', 'default_value' => '0', 'value' => '0', 'min_value' => '0', 'max_value' => '100000000'],

    // --- Community governance -----------------------------------------------
    ['setting_key' => 'governance.require_verified',     'label' => 'Only verified members vote', 'description' => 'A voter must have a verified account.', 'category' => 'governance', 'value_type' => 'bool', 'default_value' => '1', 'value' => '1'],
    ['setting_key' => 'governance.ballot_secrecy',        'label' => 'Default ballot secrecy',    'description' => 'secret hides the choice from everyone, transparent records the voter against the choice.', 'category' => 'governance', 'value_type' => 'string', 'default_value' => 'secret', 'value' => 'secret'],
    ['setting_key' => 'governance.min_candidates',       'label' => 'Minimum candidates',        'description' => 'How many candidates a position needs before the ballot may open.', 'category' => 'governance', 'value_type' => 'int', 'default_value' => '2', 'value' => '2', 'min_value' => '1', 'max_value' => '50'],
    ['setting_key' => 'governance.quorum_percent',       'label' => 'Quorum (%)',                'description' => 'Turnout a position needs before the result counts. 0 means no quorum rule.', 'category' => 'governance', 'value_type' => 'int', 'default_value' => '0', 'value' => '0', 'min_value' => '0', 'max_value' => '100'],
    ['setting_key' => 'governance.receipt_prefix',       'label' => 'Vote receipt prefix',       'description' => 'Prefix of the code a voter receives to confirm their ballot.', 'category' => 'governance', 'value_type' => 'string', 'default_value' => 'NXC', 'value' => 'NXC'],
    ['setting_key' => 'governance.max_positions',         'label' => 'Maximum positions',         'description' => 'How many positions one election may carry.', 'category' => 'governance', 'value_type' => 'int', 'default_value' => '20', 'value' => '20', 'min_value' => '1', 'max_value' => '100'],
    ['setting_key' => 'governance.nomination_min_hours', 'label' => 'Minimum nomination window (hours)', 'description' => 'How long the nomination window must stay open.', 'category' => 'governance', 'value_type' => 'int', 'default_value' => '24', 'value' => '24', 'min_value' => '1', 'max_value' => '720'],
];

$reportCategories = [
    ['cat_key' => 'spam',             'label' => 'Spam',                     'description' => 'Unsolicited or repetitive content.', 'priority' => 40, 'sort_order' => 10],
    ['cat_key' => 'scam',             'label' => 'Scam or fraud',            'description' => 'Including scams that involve coin trades.', 'priority' => 70, 'sort_order' => 20],
    ['cat_key' => 'harassment',       'label' => 'Harassment or bullying',   'description' => 'Targeted abuse or threats.', 'priority' => 60, 'sort_order' => 30],
    ['cat_key' => 'hate',             'label' => 'Hate speech',              'description' => 'Attacks on people because of who they are.', 'priority' => 75, 'sort_order' => 40],
    ['cat_key' => 'impersonation',    'label' => 'Impersonation',            'description' => 'Pretending to be somebody else.', 'priority' => 60, 'sort_order' => 50],
    ['cat_key' => 'nudity',           'label' => 'Nudity or sexual content', 'description' => 'Explicit content shared without consent.', 'priority' => 60, 'sort_order' => 60],
    ['cat_key' => 'violence',         'label' => 'Violence or threats',      'description' => 'Credible threats or glorification of violence.', 'priority' => 80, 'sort_order' => 70],
    ['cat_key' => 'child_safety',     'label' => 'Child safety',             'description' => 'Anything that puts a child at risk. Handled first, always.', 'priority' => 100, 'sort_order' => 5],
    ['cat_key' => 'illegal',          'label' => 'Illegal goods or services', 'description' => 'Drugs, weapons, fraud services and similar.', 'priority' => 80, 'sort_order' => 80],
    ['cat_key' => 'copyright',        'label' => 'Copyright or ownership',   'description' => 'Uses content that belongs to someone else.', 'priority' => 55, 'sort_order' => 90],
    ['cat_key' => 'misinformation',   'label' => 'Misinformation',           'description' => 'False claims presented as fact.', 'priority' => 50, 'sort_order' => 100],
    ['cat_key' => 'ads',              'label' => 'Unwanted ads',             'description' => 'Abuse of the broadcast or group features.', 'priority' => 35, 'sort_order' => 110],
    ['cat_key' => 'other',            'label' => 'Something else',           'description' => 'Anything that does not fit the other categories.', 'priority' => 20, 'sort_order' => 999],
];

// The price is in kobo: 50000 is five hundred naira.
$coinPackages = [
    ['name' => 'Starter',    'coins' => 500,    'bonus_coins' => 0,    'price_minor' => 50000,  'currency' => 'NGN', 'is_popular' => 0, 'sort_order' => 10],
    ['name' => 'Popular',    'coins' => 1500,   'bonus_coins' => 100,  'price_minor' => 150000, 'currency' => 'NGN', 'is_popular' => 1, 'sort_order' => 20],
    ['name' => 'Creator',   'coins' => 5000,   'bonus_coins' => 500,  'price_minor' => 500000, 'currency' => 'NGN', 'is_popular' => 0, 'sort_order' => 30],
    ['name' => 'Whale',     'coins' => 15000,  'bonus_coins' => 2000, 'price_minor' => 1200000,'currency' => 'NGN', 'is_popular' => 0, 'sort_order' => 40],
];

$subscriptionPlans = [
    ['plan_key' => 'supporter', 'name' => 'Supporter', 'price_units' => 50000, 'duration_days' => 30, 'features' => '["premium.content","premium.groups"]'],
    ['plan_key' => 'creator',   'name' => 'Creator',   'price_units' => 200000, 'duration_days' => 30, 'features' => '["premium.content","premium.groups","wallet.withdrawals"]'],
];

$languages = [
    ['code' => 'en', 'name' => 'English',    'native_name' => 'English',    'is_default' => 1, 'translations' => null],
    ['code' => 'es', 'name' => 'Spanish',    'native_name' => 'Espanol',    'is_default' => 0, 'translations' => null],
    ['code' => 'fr', 'name' => 'French',     'native_name' => 'Francais',   'is_default' => 0, 'translations' => null],
    ['code' => 'pt', 'name' => 'Portuguese', 'native_name' => 'Portugues',  'is_default' => 0, 'translations' => null],
    ['code' => 'ar', 'name' => 'Arabic',     'native_name' => 'Arabi',      'is_default' => 0, 'translations' => null],
    ['code' => 'sw', 'name' => 'Swahili',    'native_name' => 'Kiswahili',  'is_default' => 0, 'translations' => null],
];

$providerConfigurations = [
    [
        'provider_key'   => 'mock',
        'display_name'   => 'Mock (development / tests)',
        'is_active'      => 1,
        'priority'       => 100,
        'config'         => json_encode(['auto_verify' => true]),
    ],
    [
        'provider_key'   => 'prembly',
        'display_name'   => 'Prembly',
        'is_active'      => 0,
        'priority'       => 10,
        'config'         => null,
    ],
    [
        'provider_key'   => 'dojah',
        'display_name'   => 'Dojah',
        'is_active'      => 0,
        'priority'       => 20,
        'config'         => null,
    ],
    [
        'provider_key'   => 'verifyme',
        'display_name'   => 'VerifyMe',
        'is_active'      => 0,
        'priority'       => 30,
        'config'         => null,
    ],
    [
        'provider_key'   => 'smile_identity',
        'display_name'   => 'Smile Identity',
        'is_active'      => 0,
        'priority'       => 40,
        'config'         => null,
    ],
    [
        'provider_key'   => 'nimc',
        'display_name'   => 'NIMC (direct)',
        'is_active'      => 0,
        'priority'       => 50,
        'config'         => null,
    ],
];

// --- RBAC: Roles ---------------------------------------------------------
$rbacRoles = [
    ['key' => 'super_admin',  'name' => 'Super Administrator', 'description' => 'Full unrestricted access to the entire platform.', 'scope_level' => 'system', 'is_system' => 1, 'is_active' => 1],
    ['key' => 'admin',        'name' => 'Administrator',       'description' => 'General administrator with assigned permissions.', 'scope_level' => 'system', 'is_system' => 0, 'is_active' => 1],
    ['key' => 'state_coordinator', 'name' => 'State Coordinator',      'description' => 'Coordinates across all LGAs and communities within a state.', 'scope_level' => 'state', 'is_system' => 0, 'is_active' => 1],
    ['key' => 'lga_coordinator',   'name' => 'LGA Coordinator',        'description' => 'Coordinates across all communities within an LGA.', 'scope_level' => 'lga', 'is_system' => 0, 'is_active' => 1],
    ['key' => 'community_coordinator', 'name' => 'Community Coordinator', 'description' => 'Coordinates within a single community.', 'scope_level' => 'community', 'is_system' => 0, 'is_active' => 1],
    ['key' => 'group_moderator',     'name' => 'Group Moderator',      'description' => 'Moderates assigned groups and subgroups.', 'scope_level' => 'group', 'is_system' => 0, 'is_active' => 1],
    ['key' => 'business_development_admin', 'name' => 'Business Development Admin', 'description' => 'Reviews business profiles, grants extra profile slots and prices them.', 'scope_level' => 'system', 'is_system' => 0, 'is_active' => 1],
    ['key' => 'monetization_admin',  'name' => 'Monetization Admin',   'description' => 'Runs the advertising engine: placements, rate cards, campaigns and networks.', 'scope_level' => 'system', 'is_system' => 0, 'is_active' => 1],
    ['key' => 'social_admin',        'name' => 'Social Admin',         'description' => 'Runs community governance: elections, nominations and results.', 'scope_level' => 'system', 'is_system' => 0, 'is_active' => 1],
    ['key' => 'user',                'name' => 'User',                 'description' => 'Standard platform user.', 'scope_level' => 'system', 'is_system' => 0, 'is_active' => 1],
];

// --- RBAC: Permissions ---------------------------------------------------
$rbacPermissions = [
    // Role management
    ['key' => 'rbac.roles.read',      'name' => 'Read roles',                    'description' => 'View the list of roles.', 'category' => 'rbac', 'scope_level' => 'system', 'is_active' => 1],
    ['key' => 'rbac.roles.write',     'name' => 'Manage roles',                  'description' => 'Create and edit roles.', 'category' => 'rbac', 'scope_level' => 'system', 'is_active' => 1],
    ['key' => 'rbac.permissions.read','name' => 'Read permissions',              'description' => 'View the list of permissions.', 'category' => 'rbac', 'scope_level' => 'system', 'is_active' => 1],
    ['key' => 'rbac.permissions.write','name' => 'Manage permissions',           'description' => 'Create and assign permissions to roles.', 'category' => 'rbac', 'scope_level' => 'system', 'is_active' => 1],

    // Jurisdiction
    ['key' => 'rbac.jurisdiction.read', 'name' => 'Read jurisdiction',           'description' => 'View states, LGAs and communities.', 'category' => 'rbac', 'scope_level' => 'system', 'is_active' => 1],
    ['key' => 'rbac.jurisdiction.write','name' => 'Manage jurisdiction',         'description' => 'Create states, LGAs, communities and assign users.', 'category' => 'rbac', 'scope_level' => 'system', 'is_active' => 1],

    // User roles
    ['key' => 'rbac.user_roles.read',  'name' => 'Read user roles',              'description' => 'View role assignments for users.', 'category' => 'rbac', 'scope_level' => 'system', 'is_active' => 1],
    ['key' => 'rbac.user_roles.write', 'name' => 'Manage user roles',            'description' => 'Grant and revoke roles for users.', 'category' => 'rbac', 'scope_level' => 'system', 'is_active' => 1],

    // Sanctions
    ['key' => 'rbac.sanctions.read',   'name' => 'Read sanctions',               'description' => 'View sanctions applied to users.', 'category' => 'rbac', 'scope_level' => 'system', 'is_active' => 1],
    ['key' => 'rbac.sanctions.warning','name' => 'Issue warnings',               'description' => 'Issue warnings to users.', 'category' => 'rbac', 'scope_level' => 'community', 'is_active' => 1],
    ['key' => 'rbac.sanctions.mute',   'name' => 'Mute users',                   'description' => 'Mute users (restrict messaging).', 'category' => 'rbac', 'scope_level' => 'community', 'is_active' => 1],
    ['key' => 'rbac.sanctions.restrict','name' => 'Restrict users',             'description' => 'Restrict user activities.', 'category' => 'rbac', 'scope_level' => 'community', 'is_active' => 1],
    ['key' => 'rbac.sanctions.suspend','name' => 'Suspend users',                'description' => 'Suspend user accounts.', 'category' => 'rbac', 'scope_level' => 'lga', 'is_active' => 1],
    ['key' => 'rbac.sanctions.ban',    'name' => 'Ban users',                    'description' => 'Ban user accounts.', 'category' => 'rbac', 'scope_level' => 'state', 'is_active' => 1],
    ['key' => 'rbac.sanctions.freeze_wallet','name' => 'Freeze wallets',         'description' => 'Freeze user wallets.', 'category' => 'rbac', 'scope_level' => 'state', 'is_active' => 1],

    // Disputes
    ['key' => 'rbac.disputes.read',    'name' => 'Read disputes',                'description' => 'View user disputes.', 'category' => 'rbac', 'scope_level' => 'system', 'is_active' => 1],
    ['key' => 'rbac.disputes.write',   'name' => 'Manage disputes',              'description' => 'Review, resolve, reject and escalate disputes.', 'category' => 'rbac', 'scope_level' => 'community', 'is_active' => 1],

    // Self
    ['key' => 'rbac.my_permissions.read','name' => 'View own permissions',       'description' => 'View your own permissions.', 'category' => 'rbac', 'scope_level' => 'system', 'is_active' => 1],
    ['key' => 'rbac.my_jurisdiction.read','name' => 'View own jurisdiction',     'description' => 'View your own state/LGA/community.', 'category' => 'rbac', 'scope_level' => 'system', 'is_active' => 1],
    ['key' => 'rbac.users_in_jurisdiction.read','name' => 'List users in jurisdiction', 'description' => 'List users within your jurisdiction.', 'category' => 'rbac', 'scope_level' => 'community', 'is_active' => 1],

    // Community Statuses
    ['key' => 'community_statuses.publish','name' => 'Publish community statuses',      'description' => 'Publish official community status updates.', 'category' => 'status', 'scope_level' => 'community', 'is_active' => 1],
    ['key' => 'community_statuses.view',   'name' => 'View community statuses',         'description' => 'View community statuses in your jurisdiction.', 'category' => 'status', 'scope_level' => 'community', 'is_active' => 1],

    // Business profiles
    ['key' => 'business.profiles.read',    'name' => 'Read business profiles',   'description' => 'View every business profile and its owner.', 'category' => 'business', 'scope_level' => 'system', 'is_active' => 1],
    ['key' => 'business.profiles.review',  'name' => 'Review business profiles', 'description' => 'Approve, suspend or reject a business profile.', 'category' => 'business', 'scope_level' => 'system', 'is_active' => 1],
    ['key' => 'business.slots.write',      'name' => 'Grant business slots',    'description' => 'Grant or revoke an extra business profile slot and set its price.', 'category' => 'business', 'scope_level' => 'system', 'is_active' => 1],
    ['key' => 'business.records.read',     'name' => 'Read business records',   'description' => 'Look at the invoices, receipts, customers and projects of any business.', 'category' => 'business', 'scope_level' => 'system', 'is_active' => 1],

    // Advertising
    ['key' => 'ads.placements.read',       'name' => 'Read ad placements',     'description' => 'View placements and their rate cards.', 'category' => 'monetization', 'scope_level' => 'system', 'is_active' => 1],
    ['key' => 'ads.placements.write',      'name' => 'Manage ad placements',   'description' => 'Create, price, switch on and off an ad placement.', 'category' => 'monetization', 'scope_level' => 'system', 'is_active' => 1],
    ['key' => 'ads.campaigns.read',        'name' => 'Read ad campaigns',      'description' => 'View every campaign and its performance.', 'category' => 'monetization', 'scope_level' => 'system', 'is_active' => 1],
    ['key' => 'ads.campaigns.review',      'name' => 'Review ad campaigns',    'description' => 'Approve, reject, pause or end a campaign.', 'category' => 'monetization', 'scope_level' => 'system', 'is_active' => 1],
    ['key' => 'ads.campaigns.place',       'name' => 'Place administrator ads','description' => 'Place a campaign directly, without a buyer and without payment.', 'category' => 'monetization', 'scope_level' => 'system', 'is_active' => 1],
    ['key' => 'ads.networks.write',        'name' => 'Manage ad networks',     'description' => 'Register an external ad network and its measurement transport.', 'category' => 'monetization', 'scope_level' => 'system', 'is_active' => 1],

    // Community governance
    ['key' => 'governance.elections.read',   'name' => 'Read elections',       'description' => 'View elections, candidates and turnout.', 'category' => 'governance', 'scope_level' => 'system', 'is_active' => 1],
    ['key' => 'governance.elections.write',  'name' => 'Manage elections',     'description' => 'Create an election, set its schedule and open or close it.', 'category' => 'governance', 'scope_level' => 'system', 'is_active' => 1],
    ['key' => 'governance.candidates.review','name' => 'Review candidates',    'description' => 'Withdraw or disqualify a candidate.', 'category' => 'governance', 'scope_level' => 'system', 'is_active' => 1],
    ['key' => 'governance.results.publish',  'name' => 'Publish results',      'description' => 'Publish the outcome of an election and announce it.', 'category' => 'governance', 'scope_level' => 'system', 'is_active' => 1],
];

// --- RBAC: Role -> Permission assignments --------------------------------
// (role_key, permission_key)
$rbacRolePermissions = [
    // Super admin gets all permissions
    ['super_admin', 'rbac.roles.read'],
    ['super_admin', 'rbac.roles.write'],
    ['super_admin', 'rbac.permissions.read'],
    ['super_admin', 'rbac.permissions.write'],
    ['super_admin', 'rbac.jurisdiction.read'],
    ['super_admin', 'rbac.jurisdiction.write'],
    ['super_admin', 'rbac.user_roles.read'],
    ['super_admin', 'rbac.user_roles.write'],
    ['super_admin', 'rbac.sanctions.read'],
    ['super_admin', 'rbac.sanctions.warning'],
    ['super_admin', 'rbac.sanctions.mute'],
    ['super_admin', 'rbac.sanctions.restrict'],
    ['super_admin', 'rbac.sanctions.suspend'],
    ['super_admin', 'rbac.sanctions.ban'],
    ['super_admin', 'rbac.sanctions.freeze_wallet'],
    ['super_admin', 'rbac.disputes.read'],
    ['super_admin', 'rbac.disputes.write'],
    ['super_admin', 'rbac.my_permissions.read'],
    ['super_admin', 'rbac.my_jurisdiction.read'],
    ['super_admin', 'rbac.users_in_jurisdiction.read'],
    ['super_admin', 'business.profiles.read'],
    ['super_admin', 'business.profiles.review'],
    ['super_admin', 'business.slots.write'],
    ['super_admin', 'business.records.read'],
    ['super_admin', 'ads.placements.read'],
    ['super_admin', 'ads.placements.write'],
    ['super_admin', 'ads.campaigns.read'],
    ['super_admin', 'ads.campaigns.review'],
    ['super_admin', 'ads.campaigns.place'],
    ['super_admin', 'ads.networks.write'],
    ['super_admin', 'governance.elections.read'],
    ['super_admin', 'governance.elections.write'],
    ['super_admin', 'governance.candidates.review'],
    ['super_admin', 'governance.results.publish'],

    // Admin (general) gets most permissions except user role management
    ['admin', 'rbac.roles.read'],
    ['admin', 'rbac.permissions.read'],
    ['admin', 'rbac.jurisdiction.read'],
    ['admin', 'rbac.user_roles.read'],
    ['admin', 'rbac.sanctions.read'],
    ['admin', 'rbac.sanctions.warning'],
    ['admin', 'rbac.sanctions.mute'],
    ['admin', 'rbac.sanctions.restrict'],
    ['admin', 'rbac.disputes.read'],
    ['admin', 'rbac.my_permissions.read'],
    ['admin', 'rbac.my_jurisdiction.read'],
    ['admin', 'rbac.users_in_jurisdiction.read'],
    ['admin', 'business.profiles.read'],
    ['admin', 'ads.placements.read'],
    ['admin', 'ads.campaigns.read'],
    ['admin', 'governance.elections.read'],

    // Business Development Admin - the business module
    ['business_development_admin', 'business.profiles.read'],
    ['business_development_admin', 'business.profiles.review'],
    ['business_development_admin', 'business.slots.write'],
    ['business_development_admin', 'business.records.read'],
    ['business_development_admin', 'rbac.my_permissions.read'],
    ['business_development_admin', 'rbac.my_jurisdiction.read'],

    // Monetization Admin - the advertising module
    ['monetization_admin', 'ads.placements.read'],
    ['monetization_admin', 'ads.placements.write'],
    ['monetization_admin', 'ads.campaigns.read'],
    ['monetization_admin', 'ads.campaigns.review'],
    ['monetization_admin', 'ads.campaigns.place'],
    ['monetization_admin', 'ads.networks.write'],
    ['monetization_admin', 'rbac.my_permissions.read'],
    ['monetization_admin', 'rbac.my_jurisdiction.read'],

    // Social Admin - the governance module
    ['social_admin', 'governance.elections.read'],
    ['social_admin', 'governance.elections.write'],
    ['social_admin', 'governance.candidates.review'],
    ['social_admin', 'governance.results.publish'],
    ['social_admin', 'rbac.my_permissions.read'],
    ['social_admin', 'rbac.my_jurisdiction.read'],

    // State Coordinator
    ['state_coordinator', 'rbac.jurisdiction.read'],
    ['state_coordinator', 'rbac.user_roles.read'],
    ['state_coordinator', 'rbac.sanctions.read'],
    ['state_coordinator', 'rbac.sanctions.warning'],
    ['state_coordinator', 'rbac.sanctions.mute'],
    ['state_coordinator', 'rbac.sanctions.restrict'],
    ['state_coordinator', 'rbac.sanctions.suspend'],
    ['state_coordinator', 'rbac.disputes.read'],
    ['state_coordinator', 'rbac.disputes.write'],
    ['state_coordinator', 'rbac.my_permissions.read'],
    ['state_coordinator', 'rbac.my_jurisdiction.read'],
    ['state_coordinator', 'rbac.users_in_jurisdiction.read'],
    ['state_coordinator', 'community_statuses.publish'],
    ['state_coordinator', 'community_statuses.view'],

    // LGA Coordinator
    ['lga_coordinator', 'rbac.jurisdiction.read'],
    ['lga_coordinator', 'rbac.user_roles.read'],
    ['lga_coordinator', 'rbac.sanctions.read'],
    ['lga_coordinator', 'rbac.sanctions.warning'],
    ['lga_coordinator', 'rbac.sanctions.mute'],
    ['lga_coordinator', 'rbac.sanctions.restrict'],
    ['lga_coordinator', 'rbac.disputes.read'],
    ['lga_coordinator', 'rbac.disputes.write'],
    ['lga_coordinator', 'rbac.my_permissions.read'],
    ['lga_coordinator', 'rbac.my_jurisdiction.read'],
    ['lga_coordinator', 'rbac.users_in_jurisdiction.read'],
    ['lga_coordinator', 'community_statuses.publish'],
    ['lga_coordinator', 'community_statuses.view'],

    // Community Coordinator
    ['community_coordinator', 'rbac.jurisdiction.read'],
    ['community_coordinator', 'rbac.user_roles.read'],
    ['community_coordinator', 'rbac.sanctions.read'],
    ['community_coordinator', 'rbac.sanctions.warning'],
    ['community_coordinator', 'rbac.sanctions.mute'],
    ['community_coordinator', 'rbac.sanctions.restrict'],
    ['community_coordinator', 'rbac.disputes.read'],
    ['community_coordinator', 'rbac.disputes.write'],
    ['community_coordinator', 'rbac.my_permissions.read'],
    ['community_coordinator', 'rbac.my_jurisdiction.read'],
    ['community_coordinator', 'rbac.users_in_jurisdiction.read'],
    ['community_coordinator', 'community_statuses.publish'],
    ['community_coordinator', 'community_statuses.view'],

    // Group Moderator
    ['group_moderator', 'rbac.my_permissions.read'],
    ['group_moderator', 'rbac.my_jurisdiction.read'],

    // User (default)
    ['user', 'rbac.my_permissions.read'],
    ['user', 'rbac.my_jurisdiction.read'],
];

// --- RBAC: Jurisdiction seed data (example: Lagos State + Abuja FCT) --------
$rbacStates = [
    ['name' => 'Lagos State', 'code' => 'LA', 'is_active' => 1],
    ['name' => 'Abuja FCT',   'code' => 'AB', 'is_active' => 1],
];

$rbacLgas = [
    ['state_code' => 'LA', 'name' => 'Ikeja',       'code' => 'LA-IKEJA', 'is_active' => 1],
    ['state_code' => 'LA', 'name' => 'Surulere',    'code' => 'LA-SURULERE', 'is_active' => 1],
    ['state_code' => 'AB', 'name' => 'Bwari',       'code' => 'AB-BWARI', 'is_active' => 1],
    ['state_code' => 'AB', 'name' => 'Gwagwalada',  'code' => 'AB-GWAGWALADA', 'is_active' => 1],
];

$rbacWards = [
    ['lga_code' => 'LA-IKEJA', 'name' => 'Ikeja GRA',        'code' => 'LA-IKEJA-GRA', 'is_active' => 1],
    ['lga_code' => 'LA-IKEJA', 'name' => 'Opebi',            'code' => 'LA-OPEBI', 'is_active' => 1],
    ['lga_code' => 'LA-SURULERE', 'name' => 'Surulere Central', 'code' => 'LA-SURULERE-CENTRAL', 'is_active' => 1],
    ['lga_code' => 'AB-BWARI', 'name' => 'Bwari Town',       'code' => 'AB-BWARI-TOWN', 'is_active' => 1],
    ['lga_code' => 'AB-GWAGWALADA', 'name' => 'Gwagwalada Town', 'code' => 'AB-GWAGWALADA-TOWN', 'is_active' => 1],
];

// --- RBAC: Community Unit seed data (under wards) --------------------------
$rbacCommunityUnits = [
    ['ward_code' => 'LA-IKEJA-GRA', 'name' => 'Ikeja GRA Estate',     'type' => 'estate',     'status' => 'approved', 'is_active' => 1],
    ['ward_code' => 'LA-OPEBI',     'name' => 'Opebi Layout',         'type' => 'layout',     'status' => 'approved', 'is_active' => 1],
    ['ward_code' => 'LA-SURULERE-CENTRAL', 'name' => 'Surulere Village', 'type' => 'village', 'status' => 'pending',  'is_active' => 1],
    ['ward_code' => 'AB-BWARI-TOWN', 'name' => 'Bwari Campus',         'type' => 'campus',     'status' => 'approved', 'is_active' => 1],
    ['ward_code' => 'AB-GWAGWALADA-TOWN', 'name' => 'Gwagwalada Market', 'type' => 'market',  'status' => 'pending',  'is_active' => 1],
];

// --- RBAC: Nigerian Geographic Area hierarchy (recursive) ------------------
$rbacGeographicAreas = [
    // Country
    ['type' => 'country', 'name' => 'Nigeria', 'code' => 'NG', 'parent_id' => null],
    // States
    ['type' => 'state', 'name' => 'Lagos State', 'code' => 'LA', 'parent_ref' => 'LA'],
    ['type' => 'state', 'name' => 'Abuja FCT',   'code' => 'AB', 'parent_ref' => 'NG'],
    // LGAs under Lagos
    ['type' => 'lga', 'name' => 'Ikeja',       'code' => 'LA-IKEJA', 'parent_ref' => 'LA'],
    ['type' => 'lga', 'name' => 'Surulere',    'code' => 'LA-SURULERE', 'parent_ref' => 'LA'],
    // LGAs under Abuja
    ['type' => 'lga', 'name' => 'Bwari',       'code' => 'AB-BWARI', 'parent_ref' => 'AB'],
    ['type' => 'lga', 'name' => 'Gwagwalada',  'code' => 'AB-GWAGWALADA', 'parent_ref' => 'AB'],
    // Wards under Ikeja LGA
    ['type' => 'ward', 'name' => 'Ikeja GRA',        'code' => 'LA-IKEJA-GRA', 'parent_ref' => 'LA-IKEJA'],
    ['type' => 'ward', 'name' => 'Opebi',            'code' => 'LA-OPEBI', 'parent_ref' => 'LA-IKEJA'],
    // Wards under Surulere LGA
    ['type' => 'ward', 'name' => 'Surulere Central', 'code' => 'LA-SURULERE-CENTRAL', 'parent_ref' => 'LA-SURULERE'],
    // Wards under Bwari LGA
    ['type' => 'ward', 'name' => 'Bwari Town',       'code' => 'AB-BWARI-TOWN', 'parent_ref' => 'AB-BWARI'],
    // Wards under Gwagwalada LGA
    ['type' => 'ward', 'name' => 'Gwagwalada Town', 'code' => 'AB-GWAGWALADA-TOWN', 'parent_ref' => 'AB-GWAGWALADA'],
];

// --- Help Center Articles --------------------------------------------------
$helpArticles = [
    [
        'slug'        => 'emergency-sos',
        'title'       => 'Emergency SOS Network',
        'category'    => 'safety',
        'sort_order'  => 10,
        'is_published'=> 1,
        'body'        => <<<BODY
# Emergency SOS Network

JiSo's Emergency SOS system helps you quickly get help during emergencies such as robbery, assault, kidnapping, medical emergencies, accidents, fire outbreaks, domestic violence, and other distress situations.

## Activating SOS

1. Tap the **Emergency SOS button** on the app home screen.
2. Choose the emergency type: Security, Medical, Accident, Fire, Domestic Violence, or Other Distress.
3. The system immediately begins recording your location and starts a live audio stream.
4. Your preset emergency contacts are notified right away.

## Emergency Contacts

You can configure priority contacts under:
- Family
- Friends
- Neighbors
- Community Safety Volunteers

Emergency contacts receive a push notification, in-app alert, your location, live audio access, and access to an emergency chat channel.

## Escalation Layers

If no emergency contact acknowledges within the set time:

- **30 seconds**: Repeated alerts to contacts, nearby friends, and group admins.
- **60 seconds**: Verified Community Coordinators are notified.
- **90 seconds**: An emergency feed post is created, visible to your friends and coordinators.
- **120 seconds**: Visibility expands to all verified users in your ward/community, and the Proximity Rescue Network begins searching nearby volunteers.

Escalation stops when a contact acknowledges, a verified responder accepts, a coordinator accepts, or you manually cancel.

## Volunteer Responders

Verified users can register as:
- Security Volunteer
- First Aid Volunteer
- Medical Personnel
- Fire Response Volunteer
- Community Responder

Responders can accept incidents, navigate to your location, join the emergency channel, and report status updates.

## Privacy Protection

- Your exact address is hidden from the public.
- Public viewers see only an approximate location.
- Accepted responders receive precise coordinates.
- Emergency data is retained according to platform policy.

## False Alarms

Intentionally triggering false SOS alarms may result in penalties, including account restrictions. All activations are logged and reviewable by coordinators.
BODY,
    ],
    [
        'slug'        => 'using-the-chat',
        'title'       => 'Using the chat',
        'category'    => 'chat',
        'sort_order'  => 20,
        'is_published'=> 1,
        'body'        => <<<BODY
# Using the chat

The chat is where you talk to the people and the groups you belong to. This guide walks through the whole chat: the list of conversations, the unread counter, the mention sign, the reactions, the stars, the replies and the text formatting.

## The list of conversations

- Every conversation shows the name, the picture, the time of the last message and a short preview of it.
- A **blue counter** on the right tells you how many messages you have not read yet. It goes to zero as soon as you open the conversation and read it.
- A **red @ sign** next to the name means somebody mentioned you and you have not read it yet. The sign goes away when you open the conversation.
- A pin keeps a conversation at the top of the list. Open the menu in the conversation header to pin, archive or report it.

## Where a conversation opens

When you tap a conversation it opens at the **last message you saw**, not at the very bottom. The messages that came in while you were away sit below it, so you see what is new first. If the conversation is long, the older page is fetched for you automatically.

## Sending a message

- Tap the text box and write. Press **Enter** on a keyboard to send, or tap the send button.
- The paperclip sends a photo or a document, the microphone records a voice note and the clock schedules a message for later.
- Your draft is kept on the device and in your account, so a half-written message is still there on your next device.

## Replying

Tap the reply arrow on a message. The reference of the message you are replying to appears in its own row **above** the text box, so the text box keeps its full width and you can still see what you are typing. Tap the **X** on the reference to cancel the reply.

## Text formatting

Tap **Aa** above the text box to open the formatting tools, or tap the text box and the tools appear on their own.

- **B** - Bold. Write *text* between single asterisks: `*important*`
- **I** - Italic. Write the text between underscores: `_softly_`
- **H** - Heading. Start the line with a hash and a space: `# Notice`
- **S** - Strikethrough. Write the text between tildes: `~old price~`
- **•** - Bulleted list. Start the line with a dash and a space: `- first point`
- **1.** - Numbered list. Start the line with the number, a dot and a space: `1. first step`
- **🔗** - Link. Write a web address; it becomes a link that can be tapped.

Select the text first and the tool wraps it. Without a selection the tool inserts the markers and puts the cursor between them. The heading and the two lists work on the whole line, and tapping the tool a second time removes the mark again.

## Reactions

- Tap the smiley on a message to open the reaction menu.
- The menu closes as soon as you pick a reaction, and the reaction appears under the message.
- Tap the reaction itself to open the menu again. Picking another reaction replaces the old one.
- Tap the same reaction in the menu to take it back.

## Stars

Tap the star on a message to keep it. The star turns gold and stays gold, also after you close the conversation and come back. Tap it again to remove the star. All the messages you have starred are in **You > Starred messages**.

## Group chats

- A group chat shows who is in it in the header.
- Only the members of the group can read the messages.
- Group chats are not end-to-end encrypted, so the shield in the header is amber. A one-to-one chat with somebody who published a key is green.

## Encryption

A one-to-one chat shows a green **End-to-end encrypted** label when the message is encrypted on your device. Open the shield next to the name to compare the safety number with the other person. A label that says **Not end-to-end encrypted** means the message travels through the server in the clear - this is the case for group chats.

## If something goes wrong

- A message that did not arrive keeps your text in the box, so you can send it again.
- If the app shows that you are offline, the messages you read last are still shown and anything you write is sent when the connection is back.
- Use **Report** in the menu of a message or of a person to report abuse.
BODY,
    ],
    [
        'slug'        => 'your-status',
        'title'       => 'Your status',
        'category'    => 'status',
        'sort_order'  => 30,
        'is_published'=> 1,
        'body'        => <<<BODY
# Your status

A status lasts 24 hours and tells the people who follow you what you are up to. It can be text, a photo, a video or a voice recording.

## Writing a status

- Tap **Add status** at the top of the Status tab.
- Choose the kind: **Text**, **Photo**, **Video**, **GIF** or **Voice**.
- For a picture or a video, pick the file from the phone. For a voice recording, press the microphone, speak and press it again to stop.
- A **sound can be added to a picture**: choose "Add a sound to this status" and record or pick a sound. The picture is shown with the sound on it.
- The counter under the text box shows how many of the 700 characters you have used. A caption may be 300 characters long.
- A text status can be given a background colour. Pick one of the colours before you publish.

## Reading a status

- Tap a status to open it **full screen**. The picture, the video or the recording fills the screen.
- A short text is written in large letters. A long text is cut after ten lines and a **"Show more"** button opens the rest.
- A picture can be **zoomed**: pinch it with two fingers, scroll on it, or double tap it.
- Swipe to the side to go to the next status and to the next person. The bars at the top show how far you are.

## Who sees your status

The privacy of the status is chosen when you publish it: everybody, your contacts only, or nobody but you. The people who see your status can react to it, and the reactions are visible to them.

## If something goes wrong

- A status that is not shown is often a status that has **expired**: after 24 hours it is gone.
- If the microphone does not work, check that the browser was allowed to use it. The address bar of the browser shows a sign when a permission is needed.
BODY,
    ],
    [
        'slug'        => 'sharing-a-post',
        'title'       => 'Sharing a post and the paid posts',
        'category'    => 'feed',
        'sort_order'  => 40,
        'is_published'=> 1,
        'body'        => <<<BODY
# Sharing a post and the paid posts

A post in the feed can be shared into a group, sent to a friend, put on your own profile or published as a status. The shared post always keeps a link back to the original.

## The share sheet

Tap **Share** on a post. The sheet asks where the post should go:

- **A group** - the list of the groups you are in. The post is posted in the chat of the group.
- **A friend** - the list of your contacts. The post is posted in your chat with that person.
- **My profile** - the post is put on your own profile, with a card of the original above it.
- **A status** - the post is published as a status, so it disappears after 24 hours.

You can add a caption before you share. You never have to look for a conversation: the sheet only asks for the group or the person.

## Sharing outside JiSo

On a phone, **Share outside the app** gives the post to the sheet of the phone, so it can be sent to another app or saved. When the phone does not have that sheet, the link of the post is copied instead.

## The card of the original

A shared post shows the card of the post it came from, with the name of the person who shared it first. **View the original** opens the original post. This is true for a post in the feed, for a post that was shared into a chat and for a post that was shared as a status.

## Paid posts

A member who is **verified** can give a price to a post when writing it. A paid post is shown with a lock and the price in coins. The text and the media of a locked post do not leave the server: only the lock is shown.

- Tap **Unlock** and confirm. The coins are taken from your wallet and the post is opened.
- If your wallet does not have enough coins, nothing is taken and the app says so.
- A post that is free is never shown with a lock.

## The counts

Below a post you see how many reactions, comments and shares it has. The share count grows every time somebody shares the post.
BODY,
    ],
    [
        'slug'        => 'publishing-a-paid-post',
        'title'       => 'Selling a post and the profile of a person',
        'category'    => 'feed',
        'sort_order'  => 45,
        'is_published'=> 1,
        'body'        => <<<BODY
# Selling a post and the profile of a person

## A paid post

A member who is **verified** can put a price on a post. When you write a post, the composer has a **Paid** switch. When the switch is on, two things appear:

- **Price in coins** - how many coins somebody has to pay to see the post.
- **How long the access lasts** - **Lifetime access** (the buyer has the post for good) or **One time access** (the buyer has it for a number of hours - one day when you do not say).

A paid post is shown with a lock and the price. The text and the media of a locked post do not leave the server: only the lock is shown.

- Tap **Unlock** and confirm. The coins are taken from the wallet of the buyer and the post is opened.
- When the wallet does not have enough coins, nothing is taken and the app says so.
- A post that is free is never shown with a lock.

## Changing the price afterwards

The editor of a post has the same **Paid** switch. You can raise the price, lower it, change the access from lifetime to one time, or take the price away. A price of zero makes the post free again, and every buyer keeps what they bought.

## The profile of a person

The profile of a person has four tabs:

- **Posts** - the posts that person published.
- **Status** - the statuses that have not expired yet. Tap one and it opens in the same viewer as on the Status page.
- **Media** - the pictures, the videos and the podcasts (the sound) the person published.
- **Groups** - the groups the person belongs to.

You see more when you are friends: the statuses for the contacts and the posts for the contacts are there as well, and a group that is not public is only shown to the people who are in it.

## Writing to a person

**Message** in the profile of a person, and **Message** in your friends list, both open the conversation with that person straight away. You never have to look for a conversation.
BODY,
    ],
    [
        'slug'        => 'correcting-a-post',
        'title'       => 'Correcting a mistake',
        'category'    => 'feed',
        'sort_order'  => 46,
        'is_published'=> 1,
        'body'        => <<<BODY
# Correcting a mistake

Everything you write can be corrected later: a post, a status and a comment.

## How to correct a post

Tap the pencil under your own post. The editor opens with the text, who can see it and, when you are verified, the price of the post. Save and the post is corrected.

## The notice of the edit

A corrected post, status or comment says **Edited** next to its moment, so nobody is misled by what was written first.

- The notice is only added when the text really changes. Saving the same text again keeps the old notice.
- Changing who can see a post, or changing its price, is not a correction and carries no notice.
- Only the author of a post, a status or a comment may correct it.
BODY,
    ],
    [
        'slug'        => 'business-profile',
        'title'       => 'Run a business profile',
        'category'    => 'business',
        'sort_order'  => 200,
        'is_published'=> 1,
        'body'        => <<<BODY
# Run a business profile

A business profile is your shop-front inside JiSo. It is separate from your personal profile: your personal profile is who you are, the business profile is what you sell. A verified account may open one business profile free.

## Opening a profile

1. Open **You > Business**.
2. Tap **Create business profile**.
3. Give it a name, a one-line tagline and a category.
4. Add a logo, a cover photo, your phone number, WhatsApp number, address and opening hours.
5. Tap **Save**. The profile starts as a draft and can be published once an administrator approves it.

Your public page is at `/b/<your-slug>`. Share that link anywhere: it renders as a small website with your catalogue, your portfolio and a button that opens a chat with you.

## Catalogue and portfolio

The **Catalogue** holds what you sell. Each item has a name, a description, a price, a photo and a stock count. Mark an item as a service when it is something you deliver rather than something you hand over.

The **Portfolio** holds work you have already done. Each entry has a title, a description, a photo, the client and the date you finished it. This is what a new customer reads before they message you.

## Skills and opening hours

List the skills you offer in the skills field, separated by commas, and put your opening hours in the opening hours field. Both appear on your public page.

## Extra profiles

A second or third business profile is not automatic. Two separate things must happen:

1. An administrator grants you an extra slot.
2. You pay for that slot with coins.

Both the grant and the payment are recorded, so the app always knows whether a slot was given, paid for, used or revoked. If you were granted a slot, **You > Business > Extra profiles** shows the price and a **Pay** button.
BODY,
    ],
    [
        'slug'        => 'business-records',
        'title'       => 'Customers, invoices and PDF receipts',
        'category'    => 'business',
        'sort_order'  => 210,
        'is_published'=> 1,
        'body'        => <<<BODY
# Customers, invoices and PDF receipts

The business records are the part of the profile you use on the move: who your customers are, what you sold them and what still needs doing.

## Customers

Open **You > Business > Records > Customers** and add a customer with a name, a phone number, an email address, an address and a tax id. The tax id is optional, but a business that issues VAT invoices needs the buyer's tax id on the document.

## Staff

Add the people who work with you under **Records > Staff**. Give each one a name, a role, a phone number and a status. A staff member can be linked to a JiSo account, which lets them be assigned work.

## Projects and tasks

A project has a title, an optional customer, a status and a due date. Each project holds a list of tasks, and every task has a status: to do, doing or done. The project progress is the share of its tasks that are done.

## Appointments

Under **Records > Schedule** you can book an appointment with a customer, optionally with a staff member, a start time and an end time.

## Invoices, receipts and quotes

Open **Records > Documents** and raise a document. Choose the kind:

- **Invoice** asks for payment and carries a due date.
- **Receipt** confirms that payment has been taken.
- **Quote** is a price you send before the work starts.

Every document has line items with a description, a quantity and a unit price. The subtotal, the discount, the tax and the total are worked out for you.

The document number is allocated sequentially and is never reused, because Nigerian tax law requires sequential invoice numbering. A document also carries your tax id, your registration number and your address so that it works as a VAT invoice.

## The PDF

Every document can be downloaded as a PDF from its own screen. The PDF carries your business name and address, the tax id, the registration number, the buyer's name and address, the line items, the gross amount and the tax broken out separately.

The PDF is generated when you ask for it, so a change to a line item always produces a fresh document. The text is written in the standard Latin character set; characters outside that set are printed as a question mark, so a business that uses another script should check a document before sending it.

## Marking a document paid

Move the document to **Paid** when the money arrives. The date and time of payment are recorded against it.
BODY,
    ],
    [
        'slug'        => 'business-profile-admin',
        'title'       => 'Enable and price business profiles',
        'category'    => 'business',
        'sort_order'  => 220,
        'is_published'=> 1,
        'body'        => <<<BODY
# Enable and price business profiles

This page is for the Business Development Admin and the Super Admin.

## Switching the module on

The business module is made of separate flags, each of which can be on, off or limited to an allowlist:

| Flag | What it does |
|---|---|
| `business.enabled` | The module itself. Nothing works while this is off. |
| `business.profiles` | Editing the details of a profile. |
| `business.catalog` | The catalogue and the portfolio. |
| `business.records` | Customers, staff, projects and appointments. |
| `business.documents` | Invoices, receipts and quotes. |
| `business.pdf` | The PDF download. |
| `business.public_page` | The public page at `/b/<slug>`. |
| `business.extra_profiles` | Selling extra profiles for coins. |
| `business.require_verified` | Only verified accounts may open a profile. |

Open **Admin > Feature flags** to change any of them.

## The settings that matter

| Setting | Meaning |
|---|---|
| `business.max_free_profiles` | How many profiles a verified user opens without paying. |
| `business.max_profiles_per_user` | The hard cap on profiles per account. |
| `business.extra_profile_price_units` | What an extra profile costs, in coin units. |
| `business.currency` | The currency printed on documents. |
| `business.tax_label` | The label of the tax line, for example VAT. |
| `business.default_tax_percent` | The tax rate suggested on a new document. |
| `business.document_prefix` | The prefix of the sequential document numbers. |

Open **Admin > Settings** to change them.

## Reviewing a profile

Open **Admin > Business**. A new profile arrives as **Pending review**. Look at the name, the category and the contact details, then approve it or reject it with a note. A rejected profile returns to its owner as a draft with the note attached.

## Granting an extra slot

1. Find the account under **Admin > Users** and open **Business slots**.
2. Grant a slot. The price is prefilled from `business.extra_profile_price_units` and may be changed for this account.
3. The grant is recorded with your name and the time. The slot is now **available** and the owner sees a **Pay** button.

Payment is separate on purpose: the grant is the commercial decision, the payment is the money. Until both have happened the slot cannot be used. A slot that is never paid for can be revoked from the same screen, and a slot that was paid for but never used is refunded to the buyer.
BODY,
    ],
    [
        'slug'        => 'ads-buying',
        'title'       => 'Buy an ad placement',
        'category'    => 'monetization',
        'sort_order'  => 230,
        'is_published'=> 1,
        'body'        => <<<BODY
# Buy an ad placement

If the platform runs advertising, a verified account can buy space in the app with coins. The money comes out of the wallet; there is no card payment.

## Before you can buy

- Your account must be verified.
- A monetization administrator must have switched on the advertising module and at least one placement.
- Your wallet must hold the budget.

## Placing a campaign

1. Open **You > Ads**.
2. Choose a placement. Each one shows where the ad appears and what it costs.
3. Write the title and the text, add an image if you have one, and set the link the ad should open.
4. Choose how you are charged and how much you want to spend.
5. Tap **Submit for review**.

The budget is taken from your wallet and held in escrow when the campaign is approved, not when you submit it. If the campaign is rejected or ends early, the unused part comes back to your wallet.

## How you are charged

- **Per thousand impressions** charges for every thousand times the ad is shown.
- **Per person reached** charges once for every distinct person who saw the ad, however many times it appeared to them.
- **Fixed price** buys a slot for a flat fee.

The reach price needs the platform to remember who has already been counted, so the same person is never billed twice for the same campaign.

## Reading your performance

The campaign screen shows the impressions, the distinct people reached, the clicks and the coins spent. The figures update as people see the ad.

An impression is counted when the ad is rendered. A **viewable** impression additionally requires the ad to have been at least half in view for one second; the platform labels this as an approximation and does not claim it meets the industry measurement standard.

## Review

A campaign is only shown after a monetization administrator approves it. You will see the reason if it is rejected, and you can edit and resubmit it.
BODY,
    ],
    [
        'slug'        => 'ads-admin',
        'title'       => 'Placements, rate cards and ad networks',
        'category'    => 'monetization',
        'sort_order'  => 240,
        'is_published'=> 1,
        'body'        => <<<BODY
# Placements, rate cards and ad networks

This page is for the Monetization Admin and the Super Admin.

## Switching the module on

| Flag | What it does |
|---|---|
| `ads.enabled` | The advertising engine. |
| `ads.self_serve` | Verified users may buy a placement with coins. |
| `ads.impression_pricing` | Sell by the thousand impressions. |
| `ads.reach_pricing` | Sell by the distinct person reached. |
| `ads.flat_pricing` | Sell for a fixed fee. |
| `ads.clicks` | Count clicks. |
| `ads.external_networks` | Allow an external network to fill a placement. |
| `ads.google_integration` | Enable the Google publisher tag and the Google measurement transports. |
| `ads.conversion_tracking` | Record conversions and hand them back. |
| `ads.admin_placement` | Allow a campaign to be placed without payment. |
| `ads.review_required` | A campaign must be approved before it goes live. |

## Placements and rate cards

Open **Admin > Ads > Placements**. A placement is a slot in the app: the surface it appears on, whether it is charged per impression, per person or at a flat rate, and the rate card itself. The defaults come from `ads.default_cpm_units` and `ads.default_cpp_units`.

A placement is invisible to buyers until it is switched on, so switching it on is the act that puts it on sale.

## Reviewing campaigns

Open **Admin > Ads > Campaigns**. Each campaign shows the buyer, the placement, the budget, the spend and the performance. Approving a campaign moves the budget out of the buyer's wallet and into escrow; rejecting it returns the whole budget.

## Placing an ad yourself

With `ads.admin_placement` on you can create a campaign directly, with no buyer and no payment. Use it for house announcements. Administrator campaigns never touch the escrow, and the revenue report keeps them apart from paid campaigns.

## External ad networks

With `ads.external_networks` on you can register a network under **Admin > Ads > Networks**. A network carries a publisher id, the code snippet that renders the ad and a measurement transport.

The snippet is trusted code and it may only be set by the Super Admin, because a snippet can run anything in the visitor's browser. Snippets are attached to the public pages only. They are never injected into the app itself: Google's publisher policy does not allow Google ads to be integrated into a software application, and the app would break the publisher account if it did.

Two things follow from that rule and are worth knowing:

- Do not hide the ad with `display:none`, and do not let the ad cover the content. Google's own guidance forbids both.
- The ad has to be visible on a page that has content. An ad on an empty page is against the same policy.

## Handing conversions back

A network can carry a transport:

- **Google Analytics 4** sends the conversion to the Measurement Protocol endpoint. It needs a measurement id and an API secret. The secret stays on the server and is never sent to a browser. The API secret may also be supplied in the environment as `GA4_API_SECRET`, which takes precedence over the stored value.
- **Webhook** posts a signed JSON payload to a URL you choose. The signature is an HMAC of the body with the shared secret, sent in the `X-JiSo-Signature` header. This is the path that reaches Google Ads Data Manager or any other ad platform.
- **None** records the conversion locally without sending it anywhere.

The click identifiers `gclid`, `gbraid` and `wbraid` are captured on the landing request and stored with the conversion so that it can be attributed to the click that caused it.

## Settling the escrow

Impressions are not written to the ledger one by one. The value is held in escrow and moved into platform revenue in bulk. Run **Admin > Ads > Settlement**, or let the `ads_settlement` cron job do it. The interval comes from `ads.settlement_interval_minutes`.
BODY,
    ],
    [
        'slug'        => 'governance-voting',
        'title'       => 'Nominate, vote and check a result',
        'category'    => 'governance',
        'sort_order'  => 250,
        'is_published'=> 1,
        'body'        => <<<BODY
# Nominate, vote and check a result

Community governance lets a community elect its own leaders for state, local government area and ward level. It is an internal community process run inside JiSo. It is not a government election and it has no legal status; the national electoral commission has no part in it.

## Who can take part

- The election runs in one area: a state, an LGA or a ward.
- Only members who belong to that area may vote.
- Verified members may also stand for a position.
- The administrator decides at the start of an election whether the ballot is secret or transparent.

## Standing for a position

Open **You > Governance** and choose the election. While nominations are open, tap **Stand for this position**, write a slogan and a manifesto and submit. You may stand for one position in one election.

Withdraw by opening your own candidacy and tapping **Withdraw**. An administrator may disqualify a candidate with a recorded reason.

## Voting

While the ballot is open, pick a candidate for each position and tap **Cast my vote**. You receive a receipt code for every vote. Keep it: it is how you confirm that your ballot was recorded.

You get one vote per position. If the request does not go through, try again with the same choice rather than picking a different candidate: the platform will refuse a second vote for the same position, so a failed attempt cannot be used to vote twice.

## Secret or transparent ballots

- A **secret** ballot records that you voted and what you chose separately, and the choice is never shown to anybody, including the administrator. Only the totals are published.
- A **transparent** ballot records the voter against the choice. The administrator can list the ballots, and the published result says that the record is transparent.

The result screen always states which kind of ballot was used.

## Results

Results stay sealed until the ballot closes, unless the administrator has switched on live results. A running tally changes how the remaining votes are cast, which is why it is off by default.

When the result is published you see the votes and the share for each candidate, the turnout against the eligible members, and the winners. A quorum may apply: if the turnout is below the threshold the result is marked as not meeting the quorum.
BODY,
    ],
    [
        'slug'        => 'governance-admin',
        'title'       => 'Run a community election',
        'category'    => 'governance',
        'sort_order'  => 260,
        'is_published'=> 1,
        'body'        => <<<BODY
# Run a community election

This page is for the Social Admin and the Super Admin.

## Switching the module on

Governance is off until you switch it on. `governance.enabled` is the master switch. `governance.nominations` opens the nomination window, `governance.voting` opens the ballot, `governance.publish_results` allows the outcome to be published and announced, and `governance.live_results` shows the running tally while the ballot is open.

| Setting | Meaning |
|---|---|
| `governance.require_verified` | A voter must have a verified account. |
| `governance.ballot_secrecy` | The default: `secret` or `transparent`. |
| `governance.min_candidates` | How many candidates a position needs before the ballot may open. |
| `governance.quorum_percent` | The turnout a position needs. 0 means no quorum rule. |
| `governance.receipt_prefix` | The prefix of the vote receipt code. |
| `governance.max_positions` | How many positions one election may carry. |
| `governance.nomination_min_hours` | How long the nomination window must stay open. |

## Creating an election

Open **Admin > Governance > Elections** and create one. Give it a title, pick the scope (state, LGA or ward) and add the positions with the number of seats each one has.

Set the schedule: when nominations open and close, when the ballot opens and closes, and when the result is published. The nomination window has to be at least `governance.nomination_min_hours` long. The schedule is announced to the community when each stage opens.

## The stages

An election moves through draft, nominations open, voting open, closed and published. You can move it on from the election screen. The ballot cannot open until every position has at least `governance.min_candidates` candidates.

## Ballot secrecy

Set the ballot to **secret** or **transparent** when you create the election.

In a secret ballot the choice is never returned by any endpoint, including yours. The administrator sees the turnout and the totals, and each voter sees only their own receipt. The published result says that the ballot was secret.

In a transparent ballot the administrator can open the ballot list and export it. The published result says that the record is transparent.

## Results and announcements

Close the ballot, then publish. The tally is computed on the server and stored, the winners are marked and the outcome is announced to the community. A quorum that is not met is shown as such rather than hidden.

## Keeping the record

Every ballot is stored with a hash that chains it to the one before it. If a row is altered or removed later the chain no longer verifies. The chain never reveals the choice behind a ballot, so a secret ballot stays secret while the record stays tamper-evident.

Every administrative action on an election, a candidate and a result is written to the audit log.
BODY,
    ],
];

// --- Emergency event types -------------------------------------------------
// The list of emergencies a person can raise. The app reads this list from
// the API, so the screen can never offer a type the server rejects.
$emergencyEventTypes = [
    ['type_key' => 'medical',          'label' => 'Medical emergency',   'description' => 'Someone is injured, unconscious or needs medical help.',      'priority' => 10, 'is_active' => 1, 'sort_order' => 10],
    ['type_key' => 'security',         'label' => 'Security or assault',  'description' => 'Crime, attack, armed robbery or any unsafe situation.',       'priority' => 10, 'is_active' => 1, 'sort_order' => 20],
    ['type_key' => 'fire',             'label' => 'Fire',                'description' => 'A fire or a building that is burning.',                         'priority' => 15, 'is_active' => 1, 'sort_order' => 30],
    ['type_key' => 'accident',         'label' => 'Road accident',       'description' => 'A traffic accident or a crash.',                               'priority' => 20, 'is_active' => 1, 'sort_order' => 40],
    ['type_key' => 'disaster',         'label' => 'Flood or disaster',   'description' => 'Flood, storm, earthquake or another disaster.',                 'priority' => 25, 'is_active' => 1, 'sort_order' => 50],
    ['type_key' => 'domestic_violence','label' => 'Domestic violence',   'description' => 'Violence or danger at home.',                                  'priority' => 10, 'is_active' => 1, 'sort_order' => 60],
    ['type_key' => 'lost',             'label' => 'Lost or missing',    'description' => 'A child, a patient or anybody else who cannot be found.',           'priority' => 20, 'is_active' => 1, 'sort_order' => 70],
    ['type_key' => 'other',            'label' => 'Other emergency',     'description' => 'Anything else that needs urgent help.',                         'priority' => 50, 'is_active' => 1, 'sort_order' => 90],
];

return [
    'feature_flags'             => $flags,
    'settings'                  => $settings,
    'report_categories'         => $reportCategories,
    'coin_packages'             => $coinPackages,
    'subscription_plans'        => $subscriptionPlans,
    'languages'                 => $languages,
    'provider_configurations'   => $providerConfigurations,
    'rbac_roles'                => $rbacRoles,
    'rbac_permissions'          => $rbacPermissions,
    'rbac_role_permissions'     => $rbacRolePermissions,
    'rbac_states'               => $rbacStates,
    'rbac_lgas'                 => $rbacLgas,
    'rbac_wards'                => $rbacWards,
    'rbac_community_units'      => $rbacCommunityUnits,
    'rbac_geographic_areas'     => $rbacGeographicAreas,
    'help_articles'             => $helpArticles,
    'emergency_event_types'     => $emergencyEventTypes,
];
