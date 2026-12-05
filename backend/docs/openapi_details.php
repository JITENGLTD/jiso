<?php
declare(strict_types=1);

/**
 * Hand-written OpenAPI detail, merged over the generated document by
 * scripts/generate_openapi.php.
 *
 * Keyed by "METHOD /path". Anything not listed here is still documented -
 * the generator derives the summary from the controller's doc block and adds
 * the standard responses.
 *
 * @return array<string,array<string,mixed>>
 */

return [
    /* ---------------------------------------------------------------- */
    /* Authentication                                                     */
    /* ---------------------------------------------------------------- */
    'POST /api/v1/auth/register' => [
        'tag' => 'Authentication',
        'summary' => 'Create an account',
        'description' => 'Registers a user, creates the profile and wallet, records the acceptance of the current Terms and returns a token pair.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'required' => ['password'],
                        'properties' => [
                            'email' => ['type' => 'string', 'format' => 'email'],
                            'phone' => ['type' => 'string'],
                            'username' => ['type' => 'string'],
                            'name' => ['type' => 'string', 'maxLength' => 80],
                            'password' => ['type' => 'string', 'format' => 'password', 'minLength' => 8],
                            'referral_code' => ['type' => 'string'],
                            'terms_accepted' => ['type' => 'boolean', 'description' => 'Must be true when legal.require_acceptance is on.'],
                        ],
                    ],
                    'example' => [
                        'email' => 'ada@example.com',
                        'password' => 'correct horse battery staple',
                        'name' => 'Ada',
                        'terms_accepted' => true,
                    ],
                ],
            ],
        ],
        'success' => '201',
        'success_description' => 'The account was created.',
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'user' => ['$ref' => '#/components/schemas/User'],
                'tokens' => ['$ref' => '#/components/schemas/Tokens'],
                'features' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/FeatureFlag']],
                'requires_email_verification' => ['type' => 'boolean'],
                'terms_version' => ['type' => 'integer'],
            ],
        ],
        'errors' => [
            409 => 'An account with that email, phone number or username already exists.',
            422 => 'The submitted data was invalid.',
        ],
    ],
    'POST /api/v1/auth/login' => [
        'tag' => 'Authentication',
        'summary' => 'Sign in',
        'description' => 'Exchanges credentials for an access and refresh token. Repeated failures lock the account for 15 minutes.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'required' => ['identifier', 'password'],
                        'properties' => [
                            'identifier' => ['type' => 'string', 'description' => 'Email address, phone number or username.'],
                            'password' => ['type' => 'string', 'format' => 'password'],
                            'device_id' => ['type' => 'string', 'description' => 'Identifies the device for session management.'],
                            'device_name' => ['type' => 'string'],
                        ],
                    ],
                    'example' => ['identifier' => 'ada@example.com', 'password' => 'correct horse battery staple'],
                ],
            ],
        ],
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'user' => ['$ref' => '#/components/schemas/User'],
                'tokens' => ['$ref' => '#/components/schemas/Tokens'],
                'features' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/FeatureFlag']],
                'requires_terms_acceptance' => ['type' => 'boolean'],
            ],
        ],
        'errors' => [423 => 'The account is locked after too many failed attempts.'],
    ],
    'POST /api/v1/auth/refresh' => [
        'tag' => 'Authentication',
        'summary' => 'Refresh the access token',
        'description' => 'Rotates the refresh token. The previous refresh token is revoked immediately.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'required' => ['refresh_token'],
                        'properties' => ['refresh_token' => ['type' => 'string']],
                    ],
                ],
            ],
        ],
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'tokens' => ['$ref' => '#/components/schemas/Tokens'],
                'features' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/FeatureFlag']],
            ],
        ],
    ],
    'GET /api/v1/auth/me' => [
        'tag' => 'Authentication',
        'summary' => 'The signed-in user',
        'description' => 'Profile, wallet balance, the permitted feature list and whether the current Terms still have to be accepted.',
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'user' => ['$ref' => '#/components/schemas/User'],
                'wallet' => ['$ref' => '#/components/schemas/Wallet'],
                'features' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/FeatureFlag']],
                'requires_terms_acceptance' => ['type' => 'boolean'],
                'terms_version' => ['type' => 'integer'],
            ],
        ],
    ],
    'GET /api/v1/auth/features' => [
        'tag' => 'Authentication',
        'summary' => 'Permitted features and client settings',
        'description' => 'The cached permission list. The client fetches it after login and refreshes it whenever the app regains focus. A feature that is switched off server-side is also refused by the API itself.',
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'features' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/FeatureFlag']],
                'settings' => ['type' => 'object', 'additionalProperties' => true],
                'version' => ['type' => 'integer'],
            ],
        ],
    ],
    'POST /api/v1/auth/password/forgot' => [
        'tag' => 'Authentication',
        'summary' => 'Request a password reset email',
        'description' => 'Always answers the same way so that accounts cannot be enumerated.',
    ],
    'POST /api/v1/auth/password/reset' => [
        'tag' => 'Authentication',
        'summary' => 'Set a new password with a reset token',
        'description' => 'Invalidates every existing session of that account.',
        'errors' => [400 => 'The token is unknown or has expired.'],
    ],

    /* ---------------------------------------------------------------- */
    /* Chat                                                               */
    /* ---------------------------------------------------------------- */
    'GET /api/v1/conversations' => [
        'tag' => 'Chat',
        'summary' => 'List conversations',
        'description' => 'Pinned conversations first, then by most recent activity.',
        'query' => [
            'archived' => ['type' => 'integer', 'enum' => [0, 1]],
            'limit' => ['type' => 'integer'],
            'offset' => ['type' => 'integer'],
        ],
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'items' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Conversation']],
                '_meta' => ['$ref' => '#/components/schemas/Pagination'],
            ],
        ],
    ],
    'POST /api/v1/conversations' => [
        'tag' => 'Chat',
        'summary' => 'Start a conversation',
        'description' => 'Creates a direct chat (an existing one is reused) or a group.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'properties' => [
                            'user_id' => ['type' => 'integer', 'description' => 'For a direct chat.'],
                            'type' => ['type' => 'string', 'enum' => ['direct', 'group']],
                            'title' => ['type' => 'string'],
                            'member_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                        ],
                    ],
                ],
            ],
        ],
        'success' => '201',
    ],
    'GET /api/v1/conversations/{id}/messages' => [
        'tag' => 'Chat',
        'summary' => 'Fetch messages',
        'description' => 'Polling endpoint. Pass the last id you received as since_id to get only newer messages. Pass before_id to fetch the page above, which is how the app opens a conversation at the last message that was read. The empty response is under 1 KB.',
        'query' => [
            'since_id' => ['type' => 'integer', 'description' => 'Only messages with a greater id are returned.'],
            'before_id' => ['type' => 'integer', 'description' => 'Only messages with a smaller id are returned. Used to walk back to the last message that was read.'],
            'limit' => ['type' => 'integer', 'default' => 50, 'maximum' => 200],
        ],
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'items' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Message']],
                '_meta' => ['$ref' => '#/components/schemas/Cursor'],
            ],
        ],
    ],
    'POST /api/v1/conversations/{id}/messages' => [
        'tag' => 'Chat',
        'summary' => 'Send a message',
        'description' => 'Creates a message, writes the delivery receipts, updates the conversation and notifies the other members. When the text is close to an existing text the response contains a similarity_warning so the client can ask the sender to rephrase or to quote the original. A message may carry the identifier of a shared post; the reference is kept in the server-side meta of the message.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'properties' => [
                            'type' => ['type' => 'string', 'enum' => ['text', 'image', 'video', 'audio', 'voice', 'file', 'system']],
                            'body' => ['type' => 'string'],
                            'media_id' => ['type' => 'integer'],
                            'reply_to_id' => ['type' => 'integer'],
                            'quote_message_id' => ['type' => 'integer'],
                            'forwarded_from_message_id' => ['type' => 'integer'],
                            'shared_post_id' => ['type' => 'integer', 'description' => 'The post that is being shared into the conversation.'],
                            'e2e' => ['type' => 'boolean', 'description' => 'True when body carries client-side ciphertext.'],
                            'body_ciphertext' => ['type' => 'string'],
                            'nonce' => ['type' => 'string'],
                        ],
                    ],
                    'example' => ['type' => 'text', 'body' => 'See you at 8?'],
                ],
            ],
        ],
        'success' => '201',
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'message' => ['$ref' => '#/components/schemas/Message'],
                'similarity_warning' => ['type' => 'object', 'nullable' => true],
            ],
        ],
    ],
    'POST /api/v1/conversations/{id}/read' => [
        'tag' => 'Chat',
        'summary' => 'Mark messages as read',
        'description' => 'Updates the read receipts and returns the sent/delivered/read counts for the caller.',
    ],
    'POST /api/v1/conversations/{id}/typing' => [
        'tag' => 'Chat',
        'summary' => 'Signal that the user is typing',
        'description' => 'Ephemeral - the state expires after a few seconds and is never written to the database.',
    ],

    /* ---------------------------------------------------------------- */
    /* Media                                                              */
    /* ---------------------------------------------------------------- */
    'POST /api/v1/media' => [
        'tag' => 'Media',
        'summary' => 'Upload a file',
        'description' => 'Validates the real file type, re-encodes images, stores the file outside the web root and computes the content hash. When the exact hash is already known the file is not stored twice: the response reports the original uploader and the caller can share the original reference instead.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'multipart/form-data' => [
                    'schema' => [
                        'type' => 'object',
                        'required' => ['file'],
                        'properties' => [
                            'file' => ['type' => 'string', 'format' => 'binary'],
                            'kind' => ['type' => 'string', 'enum' => ['image', 'video', 'audio', 'voice', 'file']],
                            'upload_anyway' => ['type' => 'boolean', 'description' => 'Store a second copy even when the hash matches.'],
                        ],
                    ],
                ],
            ],
        ],
        'success' => '201',
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'media' => ['$ref' => '#/components/schemas/Media'],
                'duplicate' => ['type' => 'boolean'],
                'first_shared_by' => ['type' => 'object', 'nullable' => true],
                'origin_id' => ['type' => 'integer', 'nullable' => true],
            ],
        ],
        'errors' => [413 => 'The file is larger than the configured limit or the storage quota is exhausted.'],
    ],
    'GET /api/v1/media/{id}/file' => [
        'tag' => 'Media',
        'summary' => 'Download a file',
        'description' => 'Authorised delivery with HTTP range support. Premium files stay locked until the viewer unlocks them. A signed ?token= can be used instead of the bearer token.',
        'query' => ['token' => ['type' => 'string', 'description' => 'Optional expiring signed token.']],
        'success_description' => 'The file bytes.',
    ],

    /* ---------------------------------------------------------------- */
    /* Calls                                                              */
    /* ---------------------------------------------------------------- */
    'POST /api/v1/rooms' => [
        'tag' => 'Calls',
        'summary' => 'Create a call room',
        'description' => 'The room code carries at least 128 bits of entropy, so the shareable link cannot be guessed.',
        'success' => '201',
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'room_code' => ['type' => 'string'],
                'status' => ['type' => 'string'],
                'share_url' => ['type' => 'string'],
            ],
        ],
    ],
    'POST /api/v1/rooms/{code}/join' => [
        'tag' => 'Calls',
        'summary' => 'Join a call',
        'description' => 'A room holds at most two participants. A third caller is refused with 409.',
        'errors' => [409 => 'The room already has two participants.'],
    ],
    'GET /api/v1/rooms/{code}/signals' => [
        'tag' => 'Calls',
        'summary' => 'Fetch signalling messages',
        'description' => 'Only signals addressed to the caller, with an id greater than since_id. The empty response is tiny.',
        'query' => ['since_id' => ['type' => 'integer']],
    ],
    'GET /api/v1/ice-config' => [
        'tag' => 'Calls',
        'summary' => 'ICE servers and TURN credentials',
        'description' => 'TURN credentials are issued per call and are never hard-coded in the client. When no TURN provider is configured the response explains that only STUN is available.',
        'success_schema' => ['$ref' => '#/components/schemas/IceConfig'],
    ],

    /* ---------------------------------------------------------------- */
    /* The call records of the fourth wave                               */
    /* ---------------------------------------------------------------- */
    'POST /api/v1/calls' => [
        'tag' => 'Calls',
        'summary' => 'Start a call',
        'description' => 'One call is one record and one signalling room: the room is created here and its unguessable code is kept in the record, so the history and the room can never disagree. Only the caller offers - the callee waits for the offer and answers.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'required' => ['type', 'callee_id'],
                        'properties' => [
                            'type' => ['type' => 'string', 'enum' => ['voice', 'video']],
                            'callee_id' => ['type' => 'integer'],
                            'conversation_id' => ['type' => 'integer'],
                        ],
                    ],
                    'example' => ['type' => 'voice', 'callee_id' => 42],
                ],
            ],
        ],
        'success' => '201',
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'call' => ['$ref' => '#/components/schemas/Call'],
            ],
        ],
        'errors' => [409 => 'There is already a live call between the two accounts.'],
    ],
    'GET /api/v1/calls/incoming' => [
        'tag' => 'Calls',
        'summary' => 'The calls that are ringing now',
        'description' => 'The app polls this endpoint while it is open, so the other side of a call hears the ring and sees who is calling. A call that nobody answers stops ringing on its own.',
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'calls' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Call']],
            ],
        ],
    ],
    'POST /api/v1/calls/{id}/accept' => [
        'tag' => 'Calls',
        'summary' => 'Answer a call',
        'description' => 'The callee joins the signalling room, so the offer of the caller has somewhere to go. The answer carries the room code.',
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'call' => ['$ref' => '#/components/schemas/Call'],
                'room_code' => ['type' => 'string'],
            ],
        ],
        'errors' => [403 => 'This call is not yours to answer.'],
    ],
    'POST /api/v1/calls/{id}/decline' => [
        'tag' => 'Calls',
        'summary' => 'Refuse a call',
        'description' => 'The invitation itself makes the callee a participant of the room, so the person who is called can always refuse. The room is closed and the caller is told that the call was refused.',
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'call_id' => ['type' => 'integer'],
                'status' => ['type' => 'string'],
            ],
        ],
        'errors' => [403 => 'This call is not yours to refuse.'],
    ],
    'GET /api/v1/calls/history' => [
        'tag' => 'Calls',
        'summary' => 'The calls of the reader',
        'description' => 'Every call the reader took part in, with the direction (incoming or outgoing), the outcome and the length.',
    ],

    /* ---------------------------------------------------------------- */
    /* Wallet                                                             */
    /* ---------------------------------------------------------------- */
    'GET /api/v1/wallet' => [
        'tag' => 'Wallet',
        'summary' => 'Wallet balance',
        'description' => 'The balance is read from the double-entry ledger, which is the source of truth.',
        'success_schema' => ['$ref' => '#/components/schemas/Wallet'],
    ],
    'GET /api/v1/wallet/transactions' => [
        'tag' => 'Wallet',
        'summary' => 'Transaction history',
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'items' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/LedgerEntry']],
                '_meta' => ['$ref' => '#/components/schemas/Pagination'],
            ],
        ],
    ],
    'POST /api/v1/wallet/webhooks/{provider}' => [
        'tag' => 'Wallet',
        'summary' => 'Payment gateway callback',
        'description' => 'The signature is verified and the provider reference is idempotent: replaying the callback never credits a second time.',
        'requestBody' => [
            'required' => true,
            'content' => ['application/json' => ['schema' => ['type' => 'object', 'additionalProperties' => true]]],
        ],
    ],
    /* ---------------------------------------------------------------- */
    /* The ways to pay, the bank transfer and the books                  */
    /* ---------------------------------------------------------------- */
    'GET /api/v1/wallet/payment-methods' => [
        'tag' => 'Wallet',
        'summary' => 'The ways to pay',
        'description' => 'The gateways that are set up on this server, the account to pay into for a bank transfer, and the currency of the money. A method that is not configured does not appear.',
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'methods' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'key' => ['type' => 'string', 'enum' => ['paystack', 'stripe', 'bank']],
                            'label' => ['type' => 'string'],
                            'configured' => ['type' => 'boolean'],
                        ],
                    ],
                ],
                'bank_account' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string'],
                        'bank' => ['type' => 'string'],
                        'number' => ['type' => 'string'],
                        'instructions' => ['type' => 'string'],
                    ],
                ],
                'bank_ready' => ['type' => 'boolean'],
                'paystack_public_key' => ['type' => 'string'],
                'stripe_public_key' => ['type' => 'string'],
                'currency' => ['type' => 'string', 'example' => 'NGN'],
                'subunits' => ['type' => 'integer', 'description' => 'The small unit of the currency (100 kobo in a naira).'],
            ],
        ],
    ],
    'POST /api/v1/wallet/payments' => [
        'tag' => 'Wallet',
        'summary' => 'Start the purchase of coins',
        'description' => 'Starts a purchase of a coin package with the chosen provider and returns the checkout of the gateway. The same idempotency key always returns the same payment.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'required' => ['package_id'],
                        'properties' => [
                            'package_id' => ['type' => 'integer'],
                            'provider' => ['type' => 'string', 'enum' => ['paystack', 'stripe']],
                            'idempotency_key' => ['type' => 'string'],
                        ],
                    ],
                    'example' => ['package_id' => 1, 'provider' => 'paystack'],
                ],
            ],
        ],
    ],
    'POST /api/v1/wallet/payment-requests' => [
        'tag' => 'Wallet',
        'summary' => 'Send the proof of a bank transfer',
        'description' => 'The member pays into the account of the platform and sends the reference, the bank, the date and a picture of the receipt. The picture has to be a file of the member. The request waits in the queue of the administrator.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'required' => ['package_id', 'reference', 'evidence_media_id'],
                        'properties' => [
                            'package_id' => ['type' => 'integer'],
                            'reference' => ['type' => 'string', 'maxLength' => 120],
                            'bank' => ['type' => 'string'],
                            'account_name' => ['type' => 'string'],
                            'account_number' => ['type' => 'string'],
                            'paid_at' => ['type' => 'string'],
                            'note' => ['type' => 'string', 'maxLength' => 500],
                            'evidence_media_id' => ['type' => 'integer', 'description' => 'The id of the upload of the picture of the receipt.'],
                        ],
                    ],
                    'example' => [
                        'package_id' => 1,
                        'reference' => 'TRX-12345-ABC',
                        'bank' => 'Access Bank',
                        'paid_at' => '2024-05-01 10:30',
                        'evidence_media_id' => 88,
                    ],
                ],
            ],
        ],
        'success' => '201',
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'payment_request' => ['$ref' => '#/components/schemas/PaymentRequest'],
            ],
        ],
    ],
    'GET /api/v1/wallet/payment-requests' => [
        'tag' => 'Wallet',
        'summary' => 'The bank transfers of the member',
        'description' => 'Every request of the member with its state, the reason of a refusal and the number of attempts.',
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'items' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/PaymentRequest']],
                '_meta' => ['$ref' => '#/components/schemas/Pagination'],
            ],
        ],
    ],
    'POST /api/v1/wallet/payment-requests/{id}/resubmit' => [
        'tag' => 'Wallet',
        'summary' => 'Send the proof again',
        'description' => 'A refused request can be sent again with a better picture. The number of attempts grows.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'required' => ['evidence_media_id'],
                        'properties' => [
                            'reference' => ['type' => 'string'],
                            'bank' => ['type' => 'string'],
                            'account_name' => ['type' => 'string'],
                            'account_number' => ['type' => 'string'],
                            'paid_at' => ['type' => 'string'],
                            'note' => ['type' => 'string'],
                            'evidence_media_id' => ['type' => 'integer'],
                        ],
                    ],
                ],
            ],
        ],
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'payment_request' => ['$ref' => '#/components/schemas/PaymentRequest'],
            ],
        ],
    ],
    'GET /api/v1/wallet/statement' => [
        'tag' => 'Wallet',
        'summary' => 'The statement of the wallet',
        'description' => 'Every movement of the wallet in words: what caused it, the amount, the fee, the other side of the trade and the balance afterwards.',
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'items' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/StatementEntry']],
                '_meta' => ['$ref' => '#/components/schemas/Pagination'],
            ],
        ],
    ],
    'GET /api/v1/admin/accounting' => [
        'tag' => 'Admin',
        'summary' => 'The books of the platform',
        'description' => 'The naira that was received, the coins that were sold, the commission, the coins in circulation, the movements broken down by cause and the requests and the payouts that still wait for a decision.',
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'days' => ['type' => 'integer'],
                'since' => ['type' => 'string', 'format' => 'date-time'],
                'cash_minor' => ['type' => 'integer', 'description' => 'The naira the platform holds, in kobo.'],
                'currency' => ['type' => 'string', 'example' => 'NGN'],
                'coins_sold' => ['type' => 'integer'],
                'coins_sold_units' => ['type' => 'integer'],
                'sold_minor' => ['type' => 'integer'],
                'revenue_minor' => ['type' => 'integer'],
                'commission_units' => ['type' => 'integer'],
                'commission_gross' => ['type' => 'integer'],
                'coins_in_wallet' => ['type' => 'integer'],
                'by_cause' => ['type' => 'array', 'items' => ['type' => 'object']],
                'pending_payment_requests' => ['type' => 'integer'],
                'pending_withdrawals' => ['type' => 'integer'],
            ],
        ],
    ],
    'GET /api/v1/admin/payment-requests' => [
        'tag' => 'Admin',
        'summary' => 'The queue of the bank transfers',
        'description' => 'The transfers that wait for a decision, with the member who sent them and the picture of the receipt.',
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'items' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/PaymentRequest']],
                '_meta' => ['$ref' => '#/components/schemas/Pagination'],
            ],
        ],
    ],
    'POST /api/v1/admin/payment-requests/{id}/review' => [
        'tag' => 'Admin',
        'summary' => 'Confirm or refuse a bank transfer',
        'description' => 'Confirming credits the coins once and writes the money down in the books. Refusing needs a reason, so the member can send better proof. A request that was already reviewed cannot be reviewed again.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'required' => ['action'],
                        'properties' => [
                            'action' => ['type' => 'string', 'enum' => ['approve', 'reject']],
                            'note' => ['type' => 'string', 'maxLength' => 500, 'description' => 'Required when the request is refused.'],
                        ],
                    ],
                    'example' => ['action' => 'reject', 'note' => 'The receipt does not show the amount.'],
                ],
            ],
        ],
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'payment_request' => ['$ref' => '#/components/schemas/PaymentRequest'],
            ],
        ],
        'errors' => [409 => 'The request has already been reviewed.'],
    ],
    'POST /api/v1/wallet/transfers' => [
        'tag' => 'Wallet',
        'summary' => 'Request a coin transfer',
        'description' => 'Creates a trade request and a chat card that carries the permanent warning that the platform does not hold cash and does not mediate trades. The coins only move when the receiver accepts.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'required' => ['receiver_id', 'amount_units'],
                        'properties' => [
                            'receiver_id' => ['type' => 'integer'],
                            'amount_units' => ['type' => 'integer'],
                            'note' => ['type' => 'string'],
                            'conversation_id' => ['type' => 'integer'],
                        ],
                    ],
                ],
            ],
        ],
    ],

    /* ---------------------------------------------------------------- */
    /* Premium                                                            */
    /* ---------------------------------------------------------------- */
    'POST /api/v1/premium/items/{type}/{refId}/unlock' => [
        'tag' => 'Premium',
        'summary' => 'Unlock a premium item',
        'description' => 'Buys the item with coins. The ledger records the split between the creator, the platform and the referrer. The file itself stays locked until the unlock exists.',
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'unlocked' => ['type' => 'boolean'],
                'price_units' => ['type' => 'integer'],
                'breakdown' => ['type' => 'object'],
            ],
        ],
    ],

    /* ---------------------------------------------------------------- */
    /* Origin & ownership                                                 */
    /* ---------------------------------------------------------------- */
    'POST /api/v1/origin/check' => [
        'tag' => 'Origin',
        'summary' => 'Check a content hash before uploading',
        'description' => 'Reports whether the content already exists, who shared it first and the options: view the original, share the original reference, or upload anyway.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'required' => ['sha256'],
                        'properties' => ['sha256' => ['type' => 'string']],
                    ],
                ],
            ],
        ],
    ],
    'POST /api/v1/origin/quote/search' => [
        'tag' => 'Origin',
        'summary' => 'Search texts that may be quoted',
        'description' => 'Backs the /quote command. Premium texts the caller has not unlocked are never returned.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'required' => ['q'],
                        'properties' => ['q' => ['type' => 'string']],
                    ],
                ],
            ],
        ],
    ],

    /* ---------------------------------------------------------------- */
    /* Reports & moderation                                               */
    /* ---------------------------------------------------------------- */
    'POST /api/v1/reports' => [
        'tag' => 'Reports',
        'summary' => 'Report content or a person',
        'description' => 'Every category reaches the administrator queue. Child safety reports are always handled first.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'required' => ['target_type', 'target_id', 'category'],
                        'properties' => [
                            'target_type' => ['type' => 'string', 'enum' => ['user', 'message', 'post', 'comment', 'status', 'group', 'podcast', 'media']],
                            'target_id' => ['type' => 'integer'],
                            'category' => ['type' => 'string'],
                            'note' => ['type' => 'string'],
                            'evidence_media_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                            'block' => ['type' => 'boolean'],
                        ],
                    ],
                ],
            ],
        ],
        'success' => '201',
    ],

    /* ---------------------------------------------------------------- */
    /* Emergency                                                          */
    /* ---------------------------------------------------------------- */
    'GET /api/v1/emergency/types' => [
        'tag' => 'Emergency',
        'summary' => 'The catalogue of emergencies',
        'description' => 'The types of emergency a person may raise. The app reads this list, so the screen can never offer a type the server would reject.',
    ],
    'POST /api/v1/emergency/activate' => [
        'tag' => 'Emergency',
        'summary' => 'Raise an SOS',
        'description' => 'Raises the emergency, notifies the emergency contacts and starts the escalation ladder. The alarm goes out before any detail is known - the details can be added while it runs.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'required' => ['event_type'],
                        'properties' => [
                            'event_type' => ['type' => 'string', 'example' => 'medical'],
                            'title' => ['type' => 'string', 'maxLength' => 160],
                            'description' => ['type' => 'string', 'maxLength' => 1000],
                            'latitude' => ['type' => 'number'],
                            'longitude' => ['type' => 'number'],
                            'accuracy_meters' => ['type' => 'integer'],
                            'address' => ['type' => 'string', 'maxLength' => 500],
                            'source' => ['type' => 'string', 'enum' => ['quick', 'detailed', 'voice']],
                        ],
                    ],
                    'example' => ['event_type' => 'medical', 'description' => 'I fell and cannot move my leg.'],
                ],
            ],
        ],
    ],
    'POST /api/v1/emergency/{eventId}/details' => [
        'tag' => 'Emergency',
        'summary' => 'Add details to a running emergency',
        'description' => 'Somebody who could not type when the alarm went out can add the details a minute later - or dictate them. Only the person in trouble may do this.',
    ],
    'GET /api/v1/emergency/{eventId}/ladder' => [
        'tag' => 'Emergency',
        'summary' => 'The escalation ladder',
        'description' => 'Which layer has been alerted and which one comes next: emergency contacts, friends, community coordinators, LGA coordinators, state coordinators.',
    ],
    'GET /api/v1/emergency/{eventId}/deliveries' => [
        'tag' => 'Emergency',
        'summary' => 'Who was told',
        'description' => 'One line per alert: the layer, the channel, the recipient and the result. A contact that only has a phone number is recorded as "not sent" when no SMS gateway is configured - the app never pretends that it worked.',
    ],
    'POST /api/v1/emergency/{eventId}/voice/start' => [
        'tag' => 'Emergency',
        'summary' => 'Start the live voice',
        'description' => 'Marks the voice of the person in trouble as running, so the recipients know that a live voice is on its way.',
    ],
    'POST /api/v1/emergency/{eventId}/voice' => [
        'tag' => 'Emergency',
        'summary' => 'One chunk of the live voice',
        'description' => 'Stores the newest chunk of the voice. The chunk itself is an ordinary media upload; the server hands the newest chunk to whoever is listening.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'required' => ['media_id'],
                        'properties' => [
                            'media_id' => ['type' => 'integer'],
                            'duration_seconds' => ['type' => 'integer'],
                        ],
                    ],
                ],
            ],
        ],
    ],
    'POST /api/v1/emergency/{eventId}/voice/stop' => [
        'tag' => 'Emergency',
        'summary' => 'Stop the live voice',
        'description' => 'The chunks stay available so the responders can listen to what was said.',
    ],
    'GET /api/v1/emergency/{eventId}/voice' => [
        'tag' => 'Emergency',
        'summary' => 'The state of the live voice',
        'description' => 'Whether the voice is running and which chunk is the newest one.',
    ],
    'POST /api/v1/emergency/requests' => [
        'tag' => 'Emergency',
        'summary' => 'Ask for something specific',
        'description' => 'This is NOT an emergency: blood, medicine, food, a lift. The request must be complete - a category, at least one item with a quantity, a description of at least 40 characters, a place and a phone number - otherwise the server refuses it. It reaches the coordinators of the area and never wakes anybody up, unless the person asks for their emergency contacts to be told as well.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'required' => ['category', 'title', 'details', 'items'],
                        'properties' => [
                            'category' => ['type' => 'string', 'enum' => ['blood', 'medicine', 'food', 'water', 'shelter', 'transport', 'rescue_items', 'other']],
                            'title' => ['type' => 'string', 'minLength' => 5],
                            'details' => ['type' => 'string', 'minLength' => 40],
                            'urgency' => ['type' => 'string', 'enum' => ['low', 'normal', 'high']],
                            'items' => [
                                'type' => 'array',
                                'minItems' => 1,
                                'items' => [
                                    'type' => 'object',
                                    'required' => ['name'],
                                    'properties' => [
                                        'name' => ['type' => 'string'],
                                        'quantity' => ['type' => 'integer', 'minimum' => 1],
                                        'unit' => ['type' => 'string'],
                                        'notes' => ['type' => 'string'],
                                    ],
                                ],
                            ],
                            'latitude' => ['type' => 'number'],
                            'longitude' => ['type' => 'number'],
                            'address' => ['type' => 'string'],
                            'contact_phone' => ['type' => 'string'],
                            'needed_by' => ['type' => 'string'],
                            'notify_contacts' => ['type' => 'boolean'],
                        ],
                    ],
                    'example' => [
                        'category' => 'blood',
                        'title' => 'Blood needed for my mother',
                        'details' => 'My mother is in the hospital and the blood bank is out of O negative blood today.',
                        'items' => [['name' => 'blood type O-', 'quantity' => 2, 'unit' => 'pints']],
                        'address' => 'Lagos General Hospital, Yaba',
                        'contact_phone' => '+2348000000002',
                    ],
                ],
            ],
        ],
    ],
    'GET /api/v1/emergency/requests' => [
        'tag' => 'Emergency',
        'summary' => 'My requests',
        'description' => 'The requests of the signed-in user with their status.',
    ],
    'GET /api/v1/emergency/requests/nearby' => [
        'tag' => 'Emergency',
        'summary' => 'The open requests of my area',
        'description' => 'What other people near me are asking for. The exact position and the phone number of the person stay hidden until they answer.',
    ],
    'GET /api/v1/emergency/requests/{requestId}' => [
        'tag' => 'Emergency',
        'summary' => 'One request',
        'description' => 'The request with its items.',
    ],
    'POST /api/v1/emergency/requests/{requestId}/respond' => [
        'tag' => 'Emergency',
        'summary' => 'Answer a request',
        'description' => 'Accept, fulfil, decline or cancel a request. The person who asked is told.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'required' => ['action'],
                        'properties' => [
                            'action' => ['type' => 'string', 'enum' => ['accept', 'fulfil', 'decline', 'cancel']],
                            'note' => ['type' => 'string', 'maxLength' => 500],
                        ],
                    ],
                ],
            ],
        ],
    ],

    /* ---------------------------------------------------------------- */
    /* Admin                                                              */
    /* ---------------------------------------------------------------- */
    'GET /api/v1/admin/flags' => [
        'tag' => 'Admin',
        'summary' => 'All feature flags',
        'description' => 'Shows the mode of every flag: on for everybody, off for everybody, or an allow-list.',
    ],
    'POST /api/v1/admin/flags/{key}' => [
        'tag' => 'Admin',
        'summary' => 'Change a feature flag',
        'description' => 'Switches a feature between on, off and allow-list, and replaces the allow-list of users and groups. The change is enforced by the API immediately and recorded in the audit log.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'required' => ['mode'],
                        'properties' => [
                            'mode' => ['type' => 'string', 'enum' => ['on', 'off', 'allowlist']],
                            'allow_user_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                            'allow_group_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                        ],
                    ],
                    'example' => ['mode' => 'allowlist', 'allow_user_ids' => [4, 9]],
                ],
            ],
        ],
    ],
    'POST /api/v1/admin/flags/{key}/overrides' => [
        'tag' => 'Admin',
        'summary' => 'Grant or revoke a feature for one user',
        'description' => 'Per-user overrides win over the global mode in both directions.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'required' => ['user_id', 'mode'],
                        'properties' => [
                            'user_id' => ['type' => 'integer'],
                            'mode' => ['type' => 'string', 'enum' => ['grant', 'revoke', 'value']],
                            'value' => ['nullable' => true],
                        ],
                    ],
                    'example' => ['user_id' => 4, 'mode' => 'grant'],
                ],
            ],
        ],
    ],

    /* ---------------------------------------------------------------- */
    /* Business profiles                                                  */
    /* ---------------------------------------------------------------- */
    'POST /api/v1/business/profiles' => [
        'tag' => 'Business',
        'summary' => 'Open a business profile',
        'description' => 'Opens a shop-front for the signed-in account. Only a verified account may do so while business.require_verified is on. One profile comes free; every further one needs a slot that an administrator granted and that the account then paid for.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'required' => ['name'],
                        'properties' => [
                            'name' => ['type' => 'string', 'maxLength' => 160],
                            'tagline' => ['type' => 'string', 'maxLength' => 200],
                            'description' => ['type' => 'string'],
                            'category' => ['type' => 'string', 'default' => 'general'],
                            'address' => ['type' => 'string'],
                            'city' => ['type' => 'string'],
                            'phone' => ['type' => 'string'],
                            'whatsapp' => ['type' => 'string'],
                            'email' => ['type' => 'string', 'format' => 'email'],
                            'website' => ['type' => 'string'],
                            'tax_id' => ['type' => 'string', 'description' => 'The 13-digit NRS Tax ID.'],
                            'registration_number' => ['type' => 'string', 'description' => 'The CAC registration number.'],
                            'opening_hours' => ['type' => 'string'],
                            'skills' => ['type' => 'array', 'items' => ['type' => 'string']],
                        ],
                    ],
                    'example' => ['name' => 'Adeola Designs', 'category' => 'design', 'city' => 'Lagos'],
                ],
            ],
        ],
        'success' => '201',
        'success_description' => 'The profile was created as a draft.',
        'errors' => [
            '403' => 'The account is not verified, or there is no free slot and no granted one.',
        ],
    ],
    'POST /api/v1/business/profiles/{id}/documents' => [
        'tag' => 'Business',
        'summary' => 'Raise an invoice, a receipt or a quote',
        'description' => 'The number of the document is allocated in sequence, per profile and per kind, and is never handed out again. The amounts are in the minor units of the business currency (kobo when business.currency_subunits is 100).',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'required' => ['items'],
                        'properties' => [
                            'kind' => ['type' => 'string', 'enum' => ['invoice', 'receipt', 'quote']],
                            'customer_id' => ['type' => 'integer'],
                            'issue_date' => ['type' => 'string', 'format' => 'date'],
                            'due_date' => ['type' => 'string', 'format' => 'date'],
                            'is_taxable' => ['type' => 'boolean'],
                            'tax_percent' => ['type' => 'number'],
                            'discount_units' => ['type' => 'integer'],
                            'notes' => ['type' => 'string'],
                            'items' => [
                                'type' => 'array',
                                'minItems' => 1,
                                'items' => [
                                    'type' => 'object',
                                    'required' => ['description'],
                                    'properties' => [
                                        'description' => ['type' => 'string'],
                                        'quantity' => ['type' => 'number'],
                                        'unit_price_units' => ['type' => 'integer', 'description' => 'The price in minor units.'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'example' => [
                        'kind' => 'invoice',
                        'is_taxable' => true,
                        'tax_percent' => 7.5,
                        'items' => [
                            ['description' => 'Logo and brand sheet', 'quantity' => 1, 'unit_price_units' => 50000],
                        ],
                    ],
                ],
            ],
        ],
        'success' => '201',
        'success_description' => 'The document was raised and numbered.',
    ],
    'POST /api/v1/business/slots/{id}/pay' => [
        'tag' => 'Business',
        'summary' => 'Pay for a granted business slot',
        'description' => 'The price leaves the wallet once, in one ledger transaction. The slot then becomes a purchased slot and can be used to open another profile.',
        'success' => '200',
        'success_description' => 'The slot was paid for.',
        'errors' => [
            '400' => 'The slot is not waiting to be paid for.',
        ],
    ],
    'GET /api/v1/business/public/{slug}' => [
        'tag' => 'Business',
        'summary' => 'The public page of a business, as JSON',
        'description' => 'The same information that the server-rendered page /b/{slug} shows, for the app.',
    ],

    /* ---------------------------------------------------------------- */
    /* Advertising                                                        */
    /* ---------------------------------------------------------------- */
    'GET /api/v1/ads/placements' => [
        'tag' => 'Ads',
        'summary' => 'What is on sale',
        'description' => 'The placements a buyer may book, with the rate card of every pricing model.',
    ],
    'POST /api/v1/ads/campaigns' => [
        'tag' => 'Ads',
        'summary' => 'Buy a placement',
        'description' => 'Creates a campaign for the signed-in account. The budget is not taken yet: it is held in escrow when an administrator approves the campaign, and the unused part comes back when the campaign ends.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'required' => ['placement_id', 'title'],
                        'properties' => [
                            'placement_id' => ['type' => 'integer'],
                            'title' => ['type' => 'string', 'maxLength' => 120],
                            'body' => ['type' => 'string'],
                            'target_url' => ['type' => 'string'],
                            'pricing_model' => ['type' => 'string', 'enum' => ['cpm', 'cpp', 'flat']],
                            'rate_units' => ['type' => 'integer', 'description' => 'The price per thousand impressions, or per person reached.'],
                            'budget_units' => ['type' => 'integer', 'description' => 'The largest amount that may be spent, in coins.'],
                            'starts_at' => ['type' => 'string'],
                            'ends_at' => ['type' => 'string'],
                        ],
                    ],
                    'example' => [
                        'placement_id' => 1,
                        'title' => 'My advert',
                        'pricing_model' => 'cpm',
                        'rate_units' => 100,
                        'budget_units' => 1000,
                    ],
                ],
            ],
        ],
        'success' => '201',
        'success_description' => 'The campaign waits for the review.',
        'errors' => [
            '403' => 'The account is not verified.',
        ],
    ],
    'GET /api/v1/ads/serve/{key}' => [
        'tag' => 'Ads',
        'summary' => 'The ad of a placement',
        'description' => 'Serves the ad of a placement and records the impression. The response is empty when the placement has no ad to show.',
    ],
    'POST /api/v1/ads/admin/settle' => [
        'tag' => 'Ads',
        'summary' => 'Settle the advertising escrow',
        'description' => 'Moves the value of the served impressions from the escrow account to the revenue account. The cron job does the same thing every few minutes.',
    ],

    /* ---------------------------------------------------------------- */
    /* Community governance                                               */
    /* ---------------------------------------------------------------- */
    'POST /api/v1/governance/admin/elections' => [
        'tag' => 'Governance',
        'summary' => 'Call an election',
        'description' => 'Creates an election for a state, an LGA or a ward. There are no parties: the candidates are individuals. The ballot secrecy is fixed here and cannot be changed once the ballot has opened.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'required' => ['title', 'positions'],
                        'properties' => [
                            'title' => ['type' => 'string'],
                            'description' => ['type' => 'string'],
                            'scope_type' => ['type' => 'string', 'enum' => ['state', 'lga', 'ward']],
                            'scope_id' => ['type' => 'integer'],
                            'scope_name' => ['type' => 'string'],
                            'ballot_secrecy' => ['type' => 'string', 'enum' => ['secret', 'transparent']],
                            'require_verified' => ['type' => 'boolean'],
                            'nomination_opens_at' => ['type' => 'string'],
                            'nomination_closes_at' => ['type' => 'string'],
                            'voting_opens_at' => ['type' => 'string'],
                            'voting_closes_at' => ['type' => 'string'],
                            'positions' => [
                                'type' => 'array',
                                'minItems' => 1,
                                'items' => [
                                    'type' => 'object',
                                    'required' => ['title'],
                                    'properties' => [
                                        'title' => ['type' => 'string'],
                                        'description' => ['type' => 'string'],
                                        'seats' => ['type' => 'integer', 'default' => 1],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'example' => [
                        'title' => 'Ward chair 2026',
                        'scope_type' => 'ward',
                        'ballot_secrecy' => 'secret',
                        'positions' => [['title' => 'Ward chair', 'seats' => 1]],
                    ],
                ],
            ],
        ],
        'success' => '201',
        'success_description' => 'The election was created as a draft.',
    ],
    'POST /api/v1/governance/elections/{id}/vote' => [
        'tag' => 'Governance',
        'summary' => 'Cast a vote',
        'description' => 'One person, one vote: the database refuses a second ballot from the same account and returns the receipt the voter already holds. The receipt proves that the ballot was recorded, never what it was. In a secret election no endpoint ever returns the choice behind a ballot.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'required' => ['position_id', 'candidate_id'],
                        'properties' => [
                            'position_id' => ['type' => 'integer'],
                            'candidate_id' => ['type' => 'integer'],
                        ],
                    ],
                    'example' => ['position_id' => 1, 'candidate_id' => 7],
                ],
            ],
        ],
        'success' => '200',
        'success_description' => 'The ballot was recorded and the receipt returned.',
        'errors' => [
            '403' => 'The account may not vote in this election.',
        ],
    ],
    'GET /api/v1/governance/admin/elections/{id}/ballots' => [
        'tag' => 'Governance',
        'summary' => 'The ballots of a transparent election',
        'description' => 'Only a transparent election can be reconstructed. A secret election has no endpoint that returns this, not even for the administrator.',
        'errors' => [
            '403' => 'The ballot is secret, so the choices behind it are not available to anybody.',
        ],
    ],

    /* ---------------------------------------------------------------- */
    /* The public page of a business                                       */
    /* ---------------------------------------------------------------- */
    'GET /b/{slug}' => [
        'tag' => 'Public pages',
        'summary' => 'The public page of a business',
        'description' => 'The page is rendered on the server, not by the application, so that a search engine and a link preview service can read it without running any JavaScript. It is also the only page where an external publisher tag may live.',
        'success_content_type' => 'text/html',
        'success_description' => 'The page of the business.',
        'success_schema' => ['type' => 'string'],
        'errors' => [
            '404' => 'There is no business at this address.',
        ],
    ],
    'GET /api/v1/admin/analytics' => [
        'tag' => 'Admin',
        'summary' => 'Business dashboard',
        'description' => 'Reads pre-aggregated rows written by the hourly cron job, so the dashboard stays fast. Every chart carries a plain-language insight and a drill-down reference.',
        'query' => [
            'from' => ['type' => 'string', 'format' => 'date'],
            'to' => ['type' => 'string', 'format' => 'date'],
            'compare' => ['type' => 'integer', 'description' => '1 includes the previous period for comparison.'],
        ],
    ],

    /* ---------------------------------------------------------------- */
    /* The feed, the sharing and the status                               */
    /* ---------------------------------------------------------------- */
    'POST /api/v1/posts' => [
        'tag' => 'Posts',
        'summary' => 'Write a post',
        'description' => 'Writes a post in the feed. A verified member may give the post a price in coins; the price is refused for anybody else. A post may also be a share of another post, in which case the identifier of the source is kept.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'properties' => [
                            'body' => ['type' => 'string'],
                            'visibility' => ['type' => 'string', 'enum' => ['public', 'friends', 'private']],
                            'media_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                            'price_units' => ['type' => 'integer', 'minimum' => 0, 'description' => 'The price in coins. Only a verified member may set it.'],
                            'access_mode' => ['type' => 'string', 'enum' => ['permanent', 'timed'], 'description' => 'The lifetime access of the post, or the one time access that expires.'],
                            'duration_hours' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 8760, 'description' => 'How long the one time access lasts. One day is 24 hours.'],
                            'shared_post_id' => ['type' => 'integer', 'description' => 'The post that is being shared.'],
                        ],
                    ],
                    'example' => ['body' => 'The market is open again.', 'visibility' => 'public'],
                ],
            ],
        ],
        'success' => '201',
    ],
    'GET /api/v1/users/{id}/statuses' => [
        'tag' => 'Users',
        'summary' => 'The statuses of a person',
        'description' => 'The statuses that the person published and that have not expired yet. A status keeps the audience it was published with, so a status that was shared with the contacts of the person is only shown to the caller when the caller is one of those contacts. The statuses are meant to be played in the story viewer of the app.',
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'items' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'body' => ['type' => 'string', 'nullable'],
                            'caption' => ['type' => 'string', 'nullable'],
                            'privacy_mode' => ['type' => 'string'],
                            'expires_at' => ['type' => 'string'],
                            'created_at' => ['type' => 'string'],
                            'edited_at' => ['type' => 'string', 'nullable', 'description' => 'Set when the status was corrected after it was published.'],
                            'edited' => ['type' => 'boolean'],
                            'media' => ['type' => 'array', 'items' => ['type' => 'object']],
                            'author' => ['$ref' => '#/components/schemas/User'],
                        ],
                    ],
                ],
            ],
        ],
    ],
    'GET /api/v1/users/{id}/media' => [
        'tag' => 'Users',
        'summary' => 'The media of a person',
        'description' => 'The pictures, the videos and the sound that the person published, sorted into images, videos and audio. The media of the public posts is always there; the media of the posts for the contacts is there as well when the caller and the person are friends.',
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'images' => ['type' => 'array', 'items' => ['type' => 'object']],
                'videos' => ['type' => 'array', 'items' => ['type' => 'object']],
                'audio' => ['type' => 'array', 'items' => ['type' => 'object', 'description' => 'The podcasts and the voice recordings.']],
            ],
        ],
    ],
    'GET /api/v1/users/{id}/groups' => [
        'tag' => 'Users',
        'summary' => 'The groups of a person',
        'description' => 'The groups the person belongs to. Every public group is shown; a group that is not public is only shown to the people who are in it. Every group carries what the reader may do with it: the price of a paid group, whether the reader is already in it and whether the reader may join it.',
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'items' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'name' => ['type' => 'string'],
                            'description' => ['type' => 'string', 'nullable'],
                            'privacy' => ['type' => 'string'],
                            'member_count' => ['type' => 'integer'],
                            'is_premium' => ['type' => 'boolean', 'description' => 'True when the group costs coins to join.'],
                            'join_price_coins' => ['type' => 'integer', 'description' => 'The price of the group in whole coins.'],
                            'join_price_units' => ['type' => 'integer', 'description' => 'The price of the group in ledger units.'],
                            'my_status' => ['type' => 'string', 'nullable', 'description' => 'The state of the reader in this group.'],
                            'is_member' => ['type' => 'boolean', 'description' => 'True when the reader is in the group.'],
                            'can_join' => ['type' => 'boolean', 'description' => 'True when the reader may join the group: it is public and the reader is not in it yet.'],
                        ],
                    ],
                ],
            ],
        ],
    ],
    'PATCH /api/v1/statuses/{id}' => [
        'tag' => 'Status',
        'summary' => 'Correct a status',
        'description' => 'Corrects a status of the caller. The text, the caption and the audience can be changed. The notice of the edit is only added when the text really changes, so saving the same text again keeps the old notice.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'properties' => [
                            'body' => ['type' => 'string', 'maxLength' => 700],
                            'caption' => ['type' => 'string', 'maxLength' => 300],
                            'privacy_mode' => ['type' => 'string', 'enum' => ['everyone', 'contacts', 'friends', 'friends_except', 'only_share_with', 'nobody']],
                        ],
                    ],
                    'example' => ['body' => 'The market is open again, until six.'],
                ],
            ],
        ],
        'success_description' => 'The status was saved.',
        'errors' => [
            '403' => 'Only the author of a status may correct it.',
        ],
    ],
    'PATCH /api/v1/posts/{id}' => [
        'tag' => 'Feed',
        'summary' => 'Correct a post',
        'description' => 'Corrects a post of the caller. The text, the audience and the billing can be changed. The billing of a post may be raised, lowered, changed from the lifetime access to the one time access, or removed - a price of zero makes the post free again. The notice of the edit is only added when the text really changes.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'properties' => [
                            'body' => ['type' => 'string', 'maxLength' => 5000],
                            'visibility' => ['type' => 'string', 'enum' => ['public', 'friends', 'private']],
                            'price_units' => ['type' => 'integer', 'minimum' => 0, 'description' => 'The price in coins. Zero makes the post free again.'],
                            'access_mode' => ['type' => 'string', 'enum' => ['permanent', 'timed']],
                            'duration_hours' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 8760],
                        ],
                    ],
                    'example' => ['body' => 'The market is open again.', 'price_units' => 1000, 'access_mode' => 'timed', 'duration_hours' => 48],
                ],
            ],
        ],
        'success_description' => 'The post was saved.',
        'errors' => [
            '403' => 'Only the author of a post may correct it, and only a verified member may put a price on it.',
        ],
    ],
    'GET /api/v1/share/targets' => [
        'tag' => 'Share',
        'summary' => 'The places a post can be shared to',
        'description' => 'Lists the groups the caller belongs to and the friends of the caller, so the share sheet can offer them without the person having to know a conversation identifier.',
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'groups' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'name' => ['type' => 'string'],
                            'member_count' => ['type' => 'integer'],
                            'conversation_id' => ['type' => 'integer', 'nullable'],
                        ],
                    ],
                ],
                'friends' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/User']],
            ],
        ],
    ],
    'POST /api/v1/posts/{id}/share' => [
        'tag' => 'Share',
        'summary' => 'Share a post',
        'description' => 'Shares a post into the chat of a group, into the chat with a friend, onto the own profile or as a status. The server decides what may be shared where: a group the caller is not in and a person who is not a friend are refused. Every share keeps the identifier of the source, so the shared item links back to it.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'required' => ['target'],
                        'properties' => [
                            'target' => ['type' => 'string', 'enum' => ['group', 'user', 'self', 'status']],
                            'group_id' => ['type' => 'integer', 'description' => 'Needed when the target is a group.'],
                            'user_id' => ['type' => 'integer', 'description' => 'Needed when the target is a friend.'],
                            'caption' => ['type' => 'string'],
                            'visibility' => ['type' => 'string', 'description' => 'Used when the post is shared onto the own profile.'],
                        ],
                    ],
                    'example' => ['target' => 'group', 'group_id' => 12, 'caption' => 'Have a look at this'],
                ],
            ],
        ],
        'success' => '201',
        'success_description' => 'The post was shared.',
        'errors' => [
            '403' => 'The group or the person may not be used by the caller.',
        ],
    ],
    'POST /api/v1/statuses' => [
        'tag' => 'Status',
        'summary' => 'Publish a status',
        'description' => 'Publishes a status for 24 hours. A status can be text (up to 700 characters), a picture, a video, a GIF or a voice recording, and a sound can be attached to a picture. A status may also be a share of a post, in which case the identifier of the source is kept.',
        'requestBody' => [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'properties' => [
                            'type' => ['type' => 'string', 'enum' => ['text', 'image', 'video', 'gif', 'audio', 'voice']],
                            'body' => ['type' => 'string', 'maxLength' => 700],
                            'caption' => ['type' => 'string', 'maxLength' => 300],
                            'media_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'The picture or the video, and optionally the sound that goes with a picture.'],
                            'background' => ['type' => 'string', 'description' => 'The background colour of a text status.'],
                            'privacy' => ['type' => 'string', 'enum' => ['everyone', 'contacts', 'nobody']],
                            'shared_post_id' => ['type' => 'integer', 'description' => 'The post that is being shared as a status.'],
                        ],
                    ],
                    'example' => ['type' => 'text', 'body' => 'At the market', 'privacy' => 'contacts'],
                ],
            ],
        ],
        'success' => '201',
    ],

    /* ---------------------------------------------------------------- */
    /* Groups                                                            */
    /* ---------------------------------------------------------------- */
    'POST /api/v1/groups/{id}/join' => [
        'tag' => 'Groups',
        'summary' => 'Join a group',
        'description' => 'Joins a group that is not private. A group that costs coins asks first: the fee is taken from the wallet of the buyer when the join is granted, the owner of the group is paid and the platform keeps its commission. Nothing is written when the wallet of the buyer is too light.',
        'success' => '200',
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'joined' => ['type' => 'boolean'],
                'group_id' => ['type' => 'integer'],
                'member' => [
                    'type' => 'object',
                    'properties' => [
                        'user_id' => ['type' => 'integer'],
                        'role' => ['type' => 'string'],
                        'status' => ['type' => 'string'],
                        'premium_paid' => ['type' => 'boolean', 'description' => 'True when the membership was paid for.'],
                    ],
                ],
                'payment' => [
                    'type' => 'object',
                    'description' => 'Only there when the group costs coins.',
                    'properties' => [
                        'txn_id' => ['type' => 'string'],
                        'gross_units' => ['type' => 'integer'],
                        'creator_units' => ['type' => 'integer'],
                        'platform_units' => ['type' => 'integer'],
                        'referrer_units' => ['type' => 'integer'],
                    ],
                ],
            ],
        ],
        'errors' => [
            403 => 'The group is private, or the paid membership is switched off for this account.',
            400 => 'The wallet does not carry enough coins. The answer says how many coins are needed and how many there are.',
            409 => 'The reader is already a member of this group.',
        ],
    ],

    /* ---------------------------------------------------------------- */
    /* Health                                                             */
    /* ---------------------------------------------------------------- */
    'GET /api/v1/health' => [
        'tag' => 'Health',
        'summary' => 'The health of the API',
        'description' => 'Answers whether the API can serve a request right now: the database, the schema, the storage, the scheduled jobs and the outside services. The answer is 503 when the installation is down, so a monitor reads the failure without reading the body. The summary is public and holds no secret; the detailed report (report=full) names the tables, the flags and the endpoints and needs the token of HEALTHCHECK_TOKEN.',
        'query' => [
            'report' => ['type' => 'string', 'enum' => ['full'], 'description' => 'full asks for the detailed report. It needs the token.'],
            'token' => ['type' => 'string', 'description' => 'The token of the detailed report. It can also be sent as the header X-Health-Token.'],
            'fresh' => ['type' => 'boolean', 'description' => 'Skip the short hold of the report and answer with the state of this very second.'],
        ],
        'success' => '200',
        'success_description' => 'The state of the installation.',
        'success_schema' => [
            'type' => 'object',
            'properties' => [
                'status' => ['type' => 'string', 'enum' => ['healthy', 'degraded', 'down']],
                'checked_at' => ['type' => 'string', 'format' => 'date-time'],
                'app' => ['type' => 'object', 'description' => 'The name, the environment, the version of PHP and the time of the check.'],
                'database' => ['type' => 'object', 'description' => 'Whether the database answers, how fast, and how many migrations are waiting.'],
                'schema' => ['type' => 'object', 'description' => 'Whether the tables and the columns the code needs are there.'],
                'storage' => ['type' => 'object', 'description' => 'Whether the storage can be written and how much room is left.'],
                'cron' => ['type' => 'object', 'description' => 'When the scheduled jobs ran for the last time.'],
                'services' => ['type' => 'object', 'description' => 'The mail, the push to the phones and the cache.'],
                'endpoints' => ['type' => 'object', 'description' => 'How many endpoints the API has.'],
                'last_24_hours' => ['type' => 'object', 'description' => 'The failures of the last day, read from the log.'],
            ],
        ],
        'errors' => [
            403 => 'The detailed report was asked for without the right token.',
        ],
    ],
];
