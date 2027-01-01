<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Crypt;

class AbsenceCorrespondence extends Model
{
    public const WEBUNTIS = 'webuntis';

    public const OUTLOOK = 'outlook';

    protected $table = 'absence_correspondence';

    protected $casts = [
        'mailbox' => 'encrypted',
        'sender' => 'encrypted',
        'subject' => 'encrypted',
        'content' => 'encrypted',
        'attachments_checked' => 'boolean',
    ];

    protected $hidden = ['mailbox', 'sender', 'subject', 'content'];

    protected function messageAt(): Attribute
    {
        return Attribute::get(fn (string $value): CarbonImmutable => CarbonImmutable::parse($value, 'UTC'));
    }

    protected function sentAt(): Attribute
    {
        return Attribute::get(fn (?string $value): ?CarbonImmutable => $value === null ? null : CarbonImmutable::parse($value, 'UTC'));
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(AbsenceCorrespondenceAttachment::class, 'correspondence_id');
    }

    public static function storeMessages(User $owner, string $source, string $mailbox, string $mailboxKey, #[\SensitiveParameter] array $messages): void
    {
        foreach (array_chunk($messages, 20) as $batch) {
            $rows = array_map(fn (array $message): array => [
                'school_id' => $owner->school_id,
                'schoolyear_id' => $owner->schoolyear_id,
                'user_id' => $owner->id,
                'source' => $source,
                'mailbox_key' => $mailboxKey,
                'message_key' => hash('sha256', $message['id']),
                'class_name' => $message['class_name'] ?? null,
                'student_code' => $message['student_code'] ?? null,
                'message_at' => CarbonImmutable::parse($message['message_at'])->utc()->format('Y-m-d H:i:s.v'),
                'sent_at' => isset($message['sent_at']) ? CarbonImmutable::parse($message['sent_at'])->utc()->format('Y-m-d H:i:s.v') : null,
                'attachments_checked' => isset($message['attachments']) ? true : null,
                'mailbox' => Crypt::encryptString($mailbox),
                'sender' => Crypt::encryptString($message['sender']),
                'subject' => Crypt::encryptString($message['subject']),
                'content' => Crypt::encryptString($message['content']),
            ], $batch);
            static::query()->upsert($rows, ['school_id', 'schoolyear_id', 'user_id', 'source', 'mailbox_key', 'message_key'],
                ['message_at', 'sender', 'subject', 'content', 'updated_at']);

            foreach ($batch as $message) {
                if (! isset($message['attachments']) && ! isset($message['sent_at'])) {
                    continue;
                }
                $entry = static::query()->where('school_id', $owner->school_id)->where('schoolyear_id', $owner->schoolyear_id)
                    ->where('user_id', $owner->id)->where('source', $source)->where('mailbox_key', $mailboxKey)
                    ->where('message_key', hash('sha256', $message['id']))->firstOrFail(['id']);
                $details = [];
                if (isset($message['attachments'])) {
                    $details['attachments_checked'] = true;
                }
                if (isset($message['sent_at'])) {
                    $details['sent_at'] = CarbonImmutable::parse($message['sent_at'])->utc()->format('Y-m-d H:i:s.v');
                }
                $entry->forceFill($details)->save();
                foreach ($message['attachments'] ?? [] as $attachment) {
                    if (! is_array($attachment) || ! is_string($attachment['id'] ?? null) || ! is_string($attachment['name'] ?? null)) {
                        continue;
                    }
                    $identity = ['attachment_key' => hash('sha256', $attachment['id'])];
                    $values = ['name' => mb_substr($attachment['name'], 0, 512), 'size' => $attachment['size'] ?? null];
                    if (isset($attachment['original_url'])) {
                        $values['original_url'] = $attachment['original_url'];
                    }
                    $base64 = $attachment['content'] ?? null;
                    if (is_string($base64) && strlen($base64) <= 11_200_000 && base64_decode($base64, true) !== false) {
                        $values += ['content' => $base64, 'available' => true];
                    }
                    $entry->attachments()->updateOrCreate($identity, $values);
                }
            }
        }
    }
}
