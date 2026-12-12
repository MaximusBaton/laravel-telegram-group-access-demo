<?php

namespace App\Telegram;

use App\Enums\UpdateStatus;
use App\Jobs\ProcessTelegramUpdate;
use App\Models\TelegramUpdate;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Where updates arrive from the webhook and from long polling alike.
 */
final class UpdateInbox
{
    /**
     * Stores an update and queues its processing.
     *
     * @param  array<string, mixed>  $update
     * @return bool False when this update_id was already received (R02)
     */
    public function receive(array $update): bool
    {
        $updateId = $update['update_id'] ?? null;

        if (! is_int($updateId)) {
            throw new InvalidArgumentException('Not a Telegram update: no update_id.');
        }

        $type = array_key_first(array_diff_key($update, ['update_id' => true]));
        $body = $type !== null && is_array($update[$type]) ? $update[$type] : [];
        $fromId = data_get($body, 'from.id');
        // In chat_member updates, "from" is whoever made the change; the person concerned is new_chat_member.
        $subjectId = data_get($body, 'new_chat_member.user.id', $fromId);

        // The jobs table is in the same database and after_commit is off, so the update and its job
        // are saved together: a failure in between cannot leave an update that is never processed.
        return DB::transaction(function () use ($update, $updateId, $type, $fromId, $subjectId) {
            try {
                $stored = TelegramUpdate::query()->create([
                    'update_id' => $updateId,
                    'type' => is_string($type) ? $type : null,
                    'from_id' => is_int($fromId) ? $fromId : null,
                    'subject_id' => is_int($subjectId) ? $subjectId : null,
                    'payload' => $update,
                    'status' => UpdateStatus::Pending,
                ]);
            } catch (UniqueConstraintViolationException) {
                return false;
            }

            ProcessTelegramUpdate::dispatch($stored->id);

            return true;
        });
    }
}
