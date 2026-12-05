<?php
declare(strict_types=1);

/**
 * Default legal and guidance pages (version 1).
 *
 * IMPORTANT: these are drafts written to be structurally complete, not legal
 * advice. A qualified lawyer must review and replace them before the platform
 * serves real users in any jurisdiction.
 *
 * Each entry becomes the "default version" of a page. Administrators can edit
 * and publish new versions from the admin panel, and restore this default at
 * any time.
 *
 * @return array<int,array{page_key:string,title:string,summary:string,body:string}>
 */

$disclaimer = '<p><strong>Draft notice.</strong> This page is a starting template provided with the software. Have a qualified lawyer review and replace it before you rely on it.</p>';

return [
    [
        'page_key' => 'terms',
        'title'    => 'Terms and Conditions',
        'summary'  => 'The rules for using the platform.',
        'body'     => $disclaimer . '
<h2>1. Agreement</h2>
<p>By creating an account you agree to these terms, our Privacy Policy, the Community Guidelines and the Coin and Wallet Terms. If you do not agree, do not use the service.</p>

<h2>2. Your account</h2>
<p>You must give accurate registration information, keep your credentials confidential and be at least the age of digital consent in your country. You are responsible for everything done through your account. Tell us promptly if you suspect unauthorised access.</p>

<h2>3. Acceptable use</h2>
<p>You may not: break the law; harass, threaten or exploit anyone; distribute malware; scrape or overload the service; circumvent limits, bans or fees; impersonate others; or upload content you do not have the right to share. We may restrict or suspend accounts that do.</p>

<h2>4. Content</h2>
<p>You keep ownership of the content you post and grant us a licence to host, transmit and display it so the service can work. You are responsible for having the necessary rights, including for anything you share in a group or broadcast. Ownership disputes are handled through the dispute process, described in the Guidelines.</p>

<h2>5. Coins</h2>
<p>Coins are a virtual unit used inside the platform. They have no cash value outside it, cannot be exchanged for money by the platform, and may be bought, earned, spent, and privately transferred between users at our discretion. See the Coin and Wallet Terms for the full rules.</p>

<h2>6. Availability</h2>
<p>The service is provided on an "as is" and "as available" basis. We may change, suspend or discontinue features. We aim for high availability but do not guarantee uninterrupted service.</p>

<h2>7. Liability</h2>
<p>To the extent permitted by law, our total liability is limited to the amount you paid us in the twelve months before the claim. Nothing here excludes liability that cannot lawfully be excluded.</p>

<h2>8. Termination</h2>
<p>You may delete your account at any time. We may suspend or terminate accounts that break these terms. On termination your content may be deleted in line with the retention described in the Privacy Policy.</p>

<h2>9. Changes</h2>
<p>We may publish new versions of these terms. When a material change is published you will be asked to accept the new version before using the service again; the version and the time you accepted it are recorded.</p>

<h2>10. Contact</h2>
<p>Questions about these terms can be sent to the support address shown in the app.</p>',
    ],
    [
        'page_key' => 'privacy',
        'title'    => 'Privacy Policy',
        'summary'  => 'What we collect, why, and what we never keep in plain text.',
        'body'     => $disclaimer . '
<h2>What we collect</h2>
<ul>
<li><strong>Account data</strong> - email address or phone number, display name, profile photo, password hash.</li>
<li><strong>Usage data</strong> - messages you send, conversations you join, posts, calls (start, end and duration only - never audio or video), and counters used for the admin dashboard.</li>
<li><strong>Device data</strong> - device identifier and push token if you allow notifications.</li>
<li><strong>Payment data</strong> - the transaction reference and amount from our payment provider. We never see or store your card number.</li>
</ul>

<h2>End-to-end encrypted chats</h2>
<p>For 1-on-1 chats and calls, the encryption happens on your device. The server receives and stores ciphertext that it cannot read. For your protection we also do not store the plaintext of those conversations, and we cannot restore it if you lose your device and your key backup.</p>

<h2>What we do not collect</h2>
<p>We do not build advertising profiles, we do not sell personal data, and we do not scan your private chats for advertising purposes. We do not store call audio or video: calls are peer-to-peer.</p>

<h2>Legal requests</h2>
<p>We respond to valid legal process and will notify affected users unless prohibited by law.</p>

<h2>Retention</h2>
<ul>
<li>Messages and media are kept while your account is active.</li>
<li>Statuses are deleted 24 hours after posting.</li>
<li>Signalling data is deleted within minutes.</li>
<li>Call logs (start, end, duration) are kept for 12 months.</li>
<li>Payment and ledger records are kept for 7 years for accounting and tax purposes.</li>
</ul>

<h2>Your rights</h2>
<p>You can export your data (a machine-readable archive) and delete your account from within the app. Deletion removes your content, media and wallet balance, except records we must keep for legal or accounting reasons.</p>

<h2>Children</h2>
<p>The service is not directed at children under 13 (or the equivalent minimum age in your country). We delete accounts we learn belong to children.</p>',
    ],
    [
        'page_key' => 'guidelines',
        'title'    => 'Community Guidelines',
        'summary'  => 'What keeps this community worth using.',
        'body'     => $disclaimer . '
<h2>Be decent</h2>
<p>Treat people like people. No harassment, no bullying, no hate speech, no threats, no sharing someone else&rsquo;s private information.</p>

<h2>Be honest</h2>
<p>Do not impersonate others, do not create fake accounts to deceive people, and do not pass off work that is not yours as your own. If you share content that belongs to someone else, say whose it is.</p>

<h2>Keep it safe</h2>
<p>No nudity or sexual content involving minors - report it immediately, it is always treated as the highest priority. No illegal goods or services, no weapons trafficking, no instructions for self-harm or violence.</p>

<h2>Protect your money</h2>
<p>Coin trades happen outside the platform, in cash or bank transfer, with no protection from us. Never trade with someone you have not spoken to before, and never send money to "verify" an account. Report anything that looks like a scam; we will act on it.</p>

<h2>Report problems</h2>
<p>Use the report action on messages, posts, comments, statuses, groups, podcasts and media. Include evidence where you can - it helps us act faster. We will tell you what happened with your report.</p>

<h2>How we moderate</h2>
<p>Reports are triaged by priority, with child safety first. Depending on what we find we may warn a person, mute them, restrict features, suspend or ban the account, remove the content, or freeze a wallet. Every action is logged, and every banned user can appeal.</p>',
    ],
    [
        'page_key' => 'coins',
        'title'    => 'Coin and Wallet Terms',
        'summary'  => 'How coins work, including the off-platform trade warning.',
        'body'     => $disclaimer . '
<h2>1. What coins are</h2>
<p>Coins are a virtual unit used to unlock premium content, join premium groups, send tips and trade with other users. 1 coin equals 100 internal units.</p>

<h2>2. Buying coins</h2>
<p>You buy coin packages through our payment provider. When a payment is confirmed we credit your wallet. A payment reference can only ever be credited once, even if the provider sends the confirmation more than once.</p>

<h2>3. The platform does not buy coins back</h2>
<p>We do not buy coins from users and we do not sell coins for cash. The only way to turn coins into money is a private trade with another user.</p>

<h2>4. Private trades</h2>
<p>When you send or accept coins to another user, the cash payment happens entirely outside the platform. <strong>The platform does not hold cash, does not mediate the trade, does not verify that the money arrived, and cannot reverse it.</strong> Only trade with people you trust. Confirm the transfer in your banking app before you release the goods or the money.</p>

<h2>5. Fees</h2>
<p>A fee may apply to private trades and to withdrawals. The current values are shown in the app before you confirm.</p>

<h2>6. Limits</h2>
<p>New accounts, accounts with unusual activity, and accounts under review may have lower daily limits. We may freeze a wallet temporarily while we investigate suspicious activity.</p>

<h2>7. Refunds</h2>
<p>Coins already spent on premium content or unlocked items are not refundable. If a payment is charged back, the credited coins may be removed from the wallet and the account may be restricted.</p>

<h2>8. Withdrawals</h2>
<p>Creator earnings above the published minimum can be requested for payout. We approve payouts after a review period, and we may withhold a payout while a dispute or fraud investigation is open.</p>

<h2>9. No guarantee of value</h2>
<p>Coins are not an investment, they cannot be sold back to the platform, and their availability depends on the service continuing to operate.</p>',
    ],
    [
        'page_key' => 'encryption',
        'title'    => 'Your guide to encryption',
        'summary'  => 'What the shield icons mean on every screen.',
        'body'     => $disclaimer . '
<h2>The two shields</h2>
<p><strong>Green shield</strong> - end-to-end encrypted. The text of the message is encrypted on your device before it is sent. Nobody running the service can read it, including us.</p>
<p><strong>Amber shield</strong> - protected in transit only (HTTPS). The content is readable by the service while it processes it, which is what makes search, moderation, groups and the feed possible.</p>

<h2>What is end-to-end encrypted in this version</h2>
<ul>
<li>The <em>text</em> of 1-on-1 chat messages, once both devices have published an encryption key. The text is encrypted on your device, and our server only stores unreadable ciphertext. Until your contact has published a key, the chat header says "Encryption not set up yet" and the text is protected in transit only.</li>
<li>1-on-1 calls travel directly between the two devices (WebRTC). The server only introduces the two sides and never carries the media.</li>
</ul>
<p>Photos, documents and voice notes are <em>not</em> end-to-end encrypted in this version - they are stored on our servers and protected in transit. The same is true for group chats, broadcast lists, statuses, the feed and anything involving coins.</p>

<h2>Who can read what</h2>
<p>With a green shield, only you and the other person hold the keys. With an amber shield, the service can read the content while it stores and delivers it - which is also why we can search it and act on abuse reports.</p>

<h2>If you lose your device</h2>
<p>Your keys were generated on your device and the private half never leaves it. This version does not yet offer a key backup in the app, so the encrypted history of a lost device cannot be recovered by us - nobody else holds a copy of the key.</p>

<h2>Verifying each other</h2>
<p>Tap the shield in a chat header to see the safety number and a QR code. Compare it with the other person, in person or on a call you trust. If the numbers match, nobody is intercepting the conversation.</p>',
    ],
    [
        'page_key' => 'guide',
        'title'    => 'User Guide',
        'summary'  => 'A short walkthrough of the main features.',
        'body'     => $disclaimer . '
<h2>Getting started</h2>
<p>Register with an email address or phone number, add a name and a photo, and you are ready. Everything optional can be changed later from your profile.</p>

<h2>Chats</h2>
<p>Your conversations are listed on the Chats tab, most recent first. Swipe a chat to archive, pin or mute it. Long-press a message to reply, react, star, copy or delete it.</p>

<h2>Status</h2>
<p>Post a photo or a short video for 24 hours. Tap on a status to see it full-screen, and hold to pause. Use the eye icon to see who has viewed yours. Hide someone&rsquo;s status with the mute action in their profile.</p>

<h2>Feed</h2>
<p>The Feed shows posts from people you have added. Posts can be public or contacts-only, and can be liked, commented on and shared into a chat.</p>

<h2>Groups</h2>
<p>Create a group for a team, a family or a topic. Admins can set who is allowed to post, add sub-chats for smaller breakouts, and publish announcements or a media library.</p>

<h2>Calls</h2>
<p>Start a call from a chat or the Calls tab. Before the call you can check your camera and microphone. If you are on a restrictive network the call automatically falls back to a relay server.</p>

<h2>Wallet</h2>
<p>Buy coins, unlock premium content, tip creators and trade coins with contacts you trust. Your balance and every transaction are always visible in your transaction history.</p>

<h2>Privacy</h2>
<p>Decide who can see your last seen, your photo and your status from Settings &gt; Privacy. Blocking someone removes their messages from your list and stops them from messaging you.</p>',
    ],
];
