<?php
declare(strict_types=1);

/**
 * Background worker.
 *
 * Heavy work (perceptual hashing, audio fingerprints, link previews) is
 * queued in job_queue during the request and executed here, so the user
 * never waits for it.
 *
 * Schedule it every minute.
 */

require_once __DIR__ . '/bootstrap.php';

use App\Core\Db;
use App\Core\Logger;

cron_guard();

$batch = 20;
$processed = 0;
$failed = 0;

$jobs = Db::all(
    'SELECT * FROM `job_queue` WHERE `status` = \'pending\' AND `run_at` <= ? ORDER BY `id` ASC LIMIT ?',
    [Db::now(), $batch]
);

foreach ($jobs as $job) {
    // Claim the job so two concurrent runs never process it twice.
    $claimed = Db::update(
        'job_queue',
        ['status' => 'running', 'locked_at' => Db::now(), 'attempts' => (int) $job['attempts'] + 1, 'updated_at' => Db::now()],
        '`id` = ? AND `status` = \'pending\'',
        [(int) $job['id']]
    );
    if ($claimed === 0) {
        continue;
    }

    $payload = json_decode((string) ($job['payload'] ?? '{}'), true) ?: [];
    try {
        switch ((string) $job['job_type']) {
            case 'media_fingerprint':
                processMediaFingerprint($payload);
                break;
            case 'scheduled_message':
                sendScheduledMessage($payload);
                break;
            default:
                Logger::warning('Unknown job type skipped', ['type' => $job['job_type']]);
                break;
        }
        Db::update('job_queue', ['status' => 'done', 'updated_at' => Db::now()], '`id` = ?', [(int) $job['id']]);
        $processed++;
    } catch (Throwable $e) {
        Db::update('job_queue', [
            'status' => (int) $job['attempts'] + 1 >= 5 ? 'failed' : 'pending',
            'last_error' => substr($e->getMessage(), 0, 500),
            'run_at' => gmdate('Y-m-d H:i:s', time() + 60),
            'updated_at' => Db::now(),
        ], '`id` = ?', [(int) $job['id']]);
        $failed++;
        Logger::error('Job failed', ['type' => $job['job_type'], 'error' => $e->getMessage()]);
    }
}

/**
 * Compute the perceptual hash of an image and look for near duplicates.
 */
function processMediaFingerprint(array $payload): void
{
    $mediaId = (int) ($payload['media_id'] ?? 0);
    if ($mediaId <= 0) {
        return;
    }
    $media = Db::one('SELECT * FROM `media` WHERE `id` = ? LIMIT 1', [$mediaId]);
    if ($media === null) {
        return;
    }

    $phash = $media['phash'] ?? null;
    if ($phash === null || $phash === '') {
        $processor = new \App\Domain\Media\ImageProcessor();
        $phash = $processor->perceptualHash((string) $media['storage_path']);
        if ($phash !== null) {
            Db::update('media', ['phash' => $phash], '`id` = ?', [$mediaId]);
        }
    }

    if ($phash === null) {
        return;
    }

    // Register the origin record and record the fingerprint for later matching.
    if (class_exists(\App\Domain\Origin\OriginService::class)) {
        \App\Domain\Origin\OriginService::registerMedia(
            $mediaId,
            (string) ($media['sha256'] ?? ''),
            (string) $phash,
            (int) $media['owner_id']
        );
    }
}

/**
 * Send a message that the user scheduled.
 */
function sendScheduledMessage(array $payload): void
{
    $messageId = (int) ($payload['scheduled_id'] ?? 0);
    if ($messageId <= 0) {
        return;
    }
    $scheduled = Db::one('SELECT * FROM `scheduled_messages` WHERE `id` = ? LIMIT 1', [$messageId]);
    if ($scheduled === null || (string) $scheduled['status'] !== 'pending') {
        return;
    }

    // Reuse the chat module's send path so receipts and notifications behave
    // exactly like a normal message.
    $class = '\App\Domain\Chat\MessageService';
    if (!class_exists($class)) {
        return;
    }
    $sent = $class::send(
        (int) $scheduled['user_id'],
        (int) $scheduled['conversation_id'],
        [
            'type' => (string) $scheduled['type'],
            'body' => (string) ($scheduled['body'] ?? ''),
            'media_id' => $scheduled['media_id'],
        ]
    );

    Db::update('scheduled_messages', [
        'status' => 'sent',
        'sent_message_id' => is_array($sent) ? (int) ($sent['id'] ?? 0) : null,
        'updated_at' => Db::now(),
    ], '`id` = ?', [$messageId]);
}

cron_done('process_jobs', ['processed' => $processed, 'failed' => $failed]);
