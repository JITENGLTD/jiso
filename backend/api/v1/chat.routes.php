<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\SyncController;

/**
 * Chat module.
 *
 * Every route requires a signed in caller; the feature flags are enforced by
 * the router before the handler runs.
 */
return function (Router $router): void {
    // --- Conversations -------------------------------------------------
    $router->get('/api/v1/conversations', [ChatController::class, 'index'], [
        'auth' => true,
        'features' => ['chat.text'],
        'rate' => 'api',
    ]);
    $router->post('/api/v1/conversations', [ChatController::class, 'store'], [
        'auth' => true,
        'features' => ['chat.text'],
        'rate' => 'chat',
    ]);
    $router->get('/api/v1/conversations/{id}', [ChatController::class, 'show'], [
        'auth' => true,
        'features' => ['chat.text'],
        'rate' => 'api',
    ]);
    $router->patch('/api/v1/conversations/{id}', [ChatController::class, 'update'], [
        'auth' => true,
        'features' => ['chat.text'],
        'rate' => 'chat',
    ]);
    // --- Per member state: pin, archive, mute ---------------------------
    $router->post('/api/v1/conversations/{id}/pin', [ChatController::class, 'pinConversation'], [
        'auth' => true,
        'features' => ['chat.pinned_chats'],
        'rate' => 'chat',
    ]);
    $router->post('/api/v1/conversations/{id}/archive', [ChatController::class, 'archiveConversation'], [
        'auth' => true,
        'features' => ['chat.archive'],
        'rate' => 'chat',
    ]);
    $router->post('/api/v1/conversations/{id}/mute', [ChatController::class, 'muteConversation'], [
        'auth' => true,
        'features' => ['chat.mute'],
        'rate' => 'chat',
    ]);

    $router->delete('/api/v1/conversations/{id}', [ChatController::class, 'destroy'], [
        'auth' => true,
        'features' => ['chat.text'],
        'rate' => 'chat',
    ]);

    // --- Messages ------------------------------------------------------
    $router->get('/api/v1/conversations/{id}/messages', [ChatController::class, 'messages'], [
        'auth' => true,
        'features' => ['chat.text'],
        'rate' => 'poll',
    ]);
    $router->post('/api/v1/conversations/{id}/messages', [ChatController::class, 'sendMessage'], [
        'auth' => true,
        'features' => ['chat.text'],
        'rate' => 'chat',
    ]);
    $router->patch('/api/v1/messages/{messageId}', [ChatController::class, 'editMessage'], [
        'auth' => true,
        'features' => ['chat.edit_delete'],
        'rate' => 'chat',
    ]);
    $router->delete('/api/v1/messages/{messageId}', [ChatController::class, 'deleteMessage'], [
        'auth' => true,
        'features' => ['chat.edit_delete'],
        'rate' => 'chat',
    ]);
    $router->post('/api/v1/messages/{messageId}/delete-for-everyone', [ChatController::class, 'deleteForEveryone'], [
        'auth' => true,
        'features' => ['chat.delete_for_everyone'],
        'rate' => 'chat',
    ]);

    // --- Reactions, stars and pins --------------------------------------
    $router->post('/api/v1/messages/{messageId}/reactions', [ChatController::class, 'react'], [
        'auth' => true,
        'features' => ['chat.reactions'],
        'rate' => 'reaction',
    ]);
    $router->delete('/api/v1/messages/{messageId}/reactions', [ChatController::class, 'unreact'], [
        'auth' => true,
        'features' => ['chat.reactions'],
        'rate' => 'reaction',
    ]);
    $router->post('/api/v1/messages/{messageId}/star', [ChatController::class, 'star'], [
        'auth' => true,
        'features' => ['chat.starred'],
        'rate' => 'chat',
    ]);
    $router->delete('/api/v1/messages/{messageId}/star', [ChatController::class, 'unstar'], [
        'auth' => true,
        'features' => ['chat.starred'],
        'rate' => 'chat',
    ]);
    $router->post('/api/v1/messages/{messageId}/pin', [ChatController::class, 'pinConversation'], [
        'auth' => true,
        'features' => ['chat.pinned_chats'],
        'rate' => 'chat',
    ]);
    $router->delete('/api/v1/messages/{messageId}/pin', [ChatController::class, 'unpin'], [
        'auth' => true,
        'features' => ['chat.pinned_chats'],
        'rate' => 'chat',
    ]);

    // --- The delta of the mobile client ----------------------------------
    // One request answers every question a phone asks in the background.
    $router->get('/api/v1/sync', [SyncController::class, 'index'], [
        'auth' => true,
        'rate' => 'poll',
    ]);

    // --- Read receipts and typing ---------------------------------------
    $router->post('/api/v1/conversations/{id}/read', [ChatController::class, 'markRead'], [
        'auth' => true,
        'features' => ['chat.read_receipts'],
        'rate' => 'chat',
    ]);
    $router->post('/api/v1/conversations/{id}/typing', [ChatController::class, 'typing'], [
        'auth' => true,
        'features' => ['chat.typing_indicator'],
        'rate' => 'api',
    ]);
    $router->get('/api/v1/conversations/{id}/typing', [ChatController::class, 'typingUsers'], [
        'auth' => true,
        'features' => ['chat.typing_indicator'],
        'rate' => 'api',
    ]);

    // --- Search and starred messages -------------------------------------
    $router->get('/api/v1/messages/search', [ChatController::class, 'searchMessages'], [
        'auth' => true,
        'features' => ['chat.search'],
        'rate' => 'search',
    ]);
$router->get('/api/v1/messages/{messageId}/thread', [ChatController::class, 'threadMessages'], [
        'auth' => true,
        'rate' => 'api',
    ]);
    $router->get('/api/v1/messages/starred', [ChatController::class, 'starredMessages'], [
        'auth' => true,
        'features' => ['chat.starred'],
        'rate' => 'api',
    ]);

    // --- Export, drafts, scheduled messages and media ---------------------
    $router->get('/api/v1/conversations/{id}/export', [ChatController::class, 'export'], [
        'auth' => true,
        'features' => ['chat.export_backup'],
        'rate' => 'api',
    ]);
    $router->get('/api/v1/conversations/{id}/draft', [ChatController::class, 'getDraft'], [
        'auth' => true,
        'features' => ['chat.drafts'],
        'rate' => 'api',
    ]);
    $router->put('/api/v1/conversations/{id}/draft', [ChatController::class, 'putDraft'], [
        'auth' => true,
        'features' => ['chat.drafts'],
        'rate' => 'chat',
    ]);
    $router->delete('/api/v1/conversations/{id}/draft', [ChatController::class, 'deleteDraft'], [
        'auth' => true,
        'features' => ['chat.drafts'],
        'rate' => 'chat',
    ]);
    $router->get('/api/v1/conversations/{id}/scheduled-messages', [ChatController::class, 'listScheduled'], [
        'auth' => true,
        'features' => ['chat.scheduled_messages'],
        'rate' => 'api',
    ]);
    $router->post('/api/v1/conversations/{id}/scheduled-messages', [ChatController::class, 'createScheduled'], [
        'auth' => true,
        'features' => ['chat.scheduled_messages'],
        'rate' => 'chat',
    ]);
    $router->delete('/api/v1/conversations/{id}/scheduled-messages', [ChatController::class, 'deleteScheduled'], [
        'auth' => true,
        'features' => ['chat.scheduled_messages'],
        'rate' => 'chat',
    ]);
    $router->delete('/api/v1/conversations/{id}/scheduled-messages/{scheduledId}', [ChatController::class, 'deleteScheduled'], [
        'auth' => true,
        'features' => ['chat.scheduled_messages'],
        'rate' => 'chat',
    ]);
    $router->get('/api/v1/conversations/{id}/media', [ChatController::class, 'sharedMedia'], [
        'auth' => true,
        'features' => ['chat.media'],
        'rate' => 'api',
    ]);
    $router->post('/api/v1/conversations/{id}/forward', [ChatController::class, 'forward'], [
        'auth' => true,
        'features' => ['chat.text'],
        'rate' => 'chat',
    ]);
};
