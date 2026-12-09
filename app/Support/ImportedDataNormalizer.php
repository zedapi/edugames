<?php

namespace App\Support;

use App\Models\PaymentTransaction;
use App\Models\SupportMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ImportedDataNormalizer
{
    /**
     * @return array<string, int>
     */
    public function preview(): array
    {
        return [
            'content_sets' => $this->count("select count(*) as c from content_sets where slug like 'legacy-%' or cast(config as char) like '%legacy_%'"),
            'content_items' => $this->count("select count(*) as c from content_items where cast(answer_payload as char) like '%legacy_%' or cast(answer_payload as char) like '%legacy-%'"),
            'withdrawals' => $this->count("select count(*) as c from withdrawals where destination_label like 'Legacy %' or reference like 'legacy-%'"),
            'media_assets' => $this->count("select count(*) as c from media_assets where cast(metadata as char) like '%legacy%'"),
            'subscriptions' => $this->count("select count(*) as c from subscriptions where source = 'legacy'"),
            'payment_providers' => $this->count("select count(*) as c from payment_providers where code like 'legacy_%' or cast(config as char) like '%legacy%'"),
            'payment_transactions' => $this->normalizePaymentTransactions(false),
            'payment_intents' => $this->count("select count(*) as c from payment_intents where cast(metadata as char) like '%legacy_%'"),
            'users' => $this->count("select count(*) as c from users where username like 'legacy-user-%' or email like 'legacy-user-%@users.edugames.invalid'"),
            'support_import' => $this->normalizeSupportImport(),
        ];
    }

    /**
     * @return array<string, int>
     */
    public function apply(): array
    {
        return [
            'content_sets' => $this->normalizeContentSets(),
            'content_items' => $this->normalizeContentItems(),
            'withdrawals' => $this->normalizeWithdrawals(),
            'media_assets' => $this->normalizeMediaAssets(),
            'subscriptions' => $this->normalizeSubscriptions(),
            'payment_providers' => $this->normalizePaymentProviders(),
            'payment_transactions' => $this->normalizePaymentTransactions(),
            'payment_intents' => $this->normalizePaymentIntents(),
            'users' => $this->normalizeUsers(),
            'support_import' => $this->normalizeSupportImport(apply: true),
        ];
    }

    private function normalizeContentSets(): int
    {
        $updated = 0;

        DB::table('content_sets')
            ->select(['id', 'slug', 'config'])
            ->where(function ($query): void {
                $query->where('slug', 'like', 'legacy-%')
                    ->orWhereRaw("cast(config as char) like '%legacy_%'");
            })
            ->orderBy('id')
            ->chunkById(200, function ($rows) use (&$updated): void {
                foreach ($rows as $row) {
                    $slug = (string) $row->slug;
                    $config = $this->decodeJsonObject($row->config);

                    $normalizedSlug = $this->normalizeLegacySlug($slug, (int) $row->id);
                    $normalizedConfig = $this->removeKeysRecursive($config, [
                        'legacy_subject_id',
                        'legacy_import',
                        'legacy_set_id',
                    ]);

                    if ($normalizedSlug === $slug && $normalizedConfig === $config) {
                        continue;
                    }

                    DB::table('content_sets')->where('id', $row->id)->update([
                        'slug' => $normalizedSlug,
                        'config' => $this->encodeJson($normalizedConfig),
                    ]);

                    $updated++;
                }
            });

        return $updated;
    }

    private function normalizeContentItems(): int
    {
        $updated = 0;

        DB::table('content_items')
            ->select(['id', 'answer_payload'])
            ->whereRaw("cast(answer_payload as char) like '%legacy_%' or cast(answer_payload as char) like '%legacy-%'")
            ->orderBy('id')
            ->chunkById(200, function ($rows) use (&$updated): void {
                foreach ($rows as $row) {
                    $payload = $this->decodeJsonObject($row->answer_payload);
                    $normalized = $this->normalizeContentPayload($payload);

                    if ($normalized === $payload) {
                        continue;
                    }

                    DB::table('content_items')->where('id', $row->id)->update([
                        'answer_payload' => $this->encodeJson($normalized),
                    ]);

                    $updated++;
                }
            });

        return $updated;
    }

    private function normalizeWithdrawals(): int
    {
        $updated = 0;

        DB::table('withdrawals')
            ->select(['id', 'destination_label', 'reference'])
            ->where(function ($query): void {
                $query->where('destination_label', 'like', 'Legacy %')
                    ->orWhere('reference', 'like', 'legacy-%');
            })
            ->orderBy('id')
            ->chunkById(100, function ($rows) use (&$updated): void {
                foreach ($rows as $row) {
                    $reference = (string) $row->reference;

                    DB::table('withdrawals')->where('id', $row->id)->update([
                        'destination_label' => 'Withdrawal',
                        'reference' => str_starts_with($reference, 'legacy-')
                            ? str_replace('legacy-', 'import-', $reference)
                            : $reference,
                    ]);

                    $updated++;
                }
            });

        return $updated;
    }

    private function normalizeMediaAssets(): int
    {
        $updated = 0;

        DB::table('media_assets')
            ->select(['id', 'metadata'])
            ->whereRaw("cast(metadata as char) like '%legacy%'")
            ->orderBy('id')
            ->chunkById(200, function ($rows) use (&$updated): void {
                foreach ($rows as $row) {
                    $metadata = $this->decodeJsonObject($row->metadata);
                    $normalized = $this->normalizeMediaMetadata($metadata);

                    if ($normalized === $metadata) {
                        continue;
                    }

                    DB::table('media_assets')->where('id', $row->id)->update([
                        'metadata' => $this->encodeJson($normalized),
                    ]);

                    $updated++;
                }
            });

        return $updated;
    }

    private function normalizeSubscriptions(): int
    {
        return DB::table('subscriptions')
            ->where('source', 'legacy')
            ->update(['source' => 'import']);
    }

    private function normalizePaymentProviders(): int
    {
        $updated = 0;
        $codeMap = [
            'legacy_card' => ['code' => 'import_card', 'name' => 'Card'],
            'legacy_cash' => ['code' => 'import_cash', 'name' => 'Cash'],
            'legacy_payme' => ['code' => 'import_payme', 'name' => 'Payme'],
            'legacy_transfer' => ['code' => 'import_transfer', 'name' => 'Transfer'],
            'legacy_other' => ['code' => 'import_other', 'name' => 'Other'],
        ];

        DB::table('payment_providers')
            ->select(['id', 'code', 'name', 'config'])
            ->where(function ($query): void {
                $query->where('code', 'like', 'legacy_%')
                    ->orWhereRaw("cast(config as char) like '%legacy%'");
            })
            ->orderBy('id')
            ->chunkById(100, function ($rows) use (&$updated, $codeMap): void {
                foreach ($rows as $row) {
                    $config = $this->decodeJsonObject($row->config);
                    $normalizedConfig = $config;

                    if (($normalizedConfig['source'] ?? null) === 'legacy_import') {
                        $normalizedConfig['source'] = 'import';
                    }

                    $mapping = $codeMap[(string) $row->code] ?? null;
                    $values = [
                        'config' => $normalizedConfig,
                    ];

                    if ($mapping !== null) {
                        $values['code'] = $mapping['code'];
                        $values['name'] = $mapping['name'];
                    }

                    $values['config'] = $this->encodeJson($normalizedConfig);

                    DB::table('payment_providers')->where('id', $row->id)->update($values);
                    $updated++;
                }
            });

        return $updated;
    }

    private function normalizePaymentTransactions(bool $apply = true): int
    {
        $updated = 0;

        // The payload is encrypted at rest, so every row is read and written through the
        // model: a raw update would store ciphertext decoded as `[]`. The payload half of
        // the old `LIKE` cannot survive ciphertext either, so the scan is the whole table.
        PaymentTransaction::query()
            ->select(['id', 'idempotency_key', 'payload'])
            ->orderBy('id')
            ->chunkById(200, function ($rows) use (&$updated, $apply): void {
                foreach ($rows as $transaction) {
                    $payload = is_array($transaction->payload) ? $transaction->payload : null;
                    $normalizedPayload = $payload === null ? null : $this->renameKeysRecursive($payload, [
                        'legacy_id' => 'source_id',
                        'legacy_payment_id' => 'source_payment_id',
                        'legacy_token' => 'source_token',
                    ]);

                    $key = (string) $transaction->idempotency_key;
                    $changes = [];

                    if (str_starts_with($key, 'legacy-')) {
                        $changes['idempotency_key'] = 'import-'.substr($key, strlen('legacy-'));
                    }

                    if ($normalizedPayload !== $payload) {
                        $changes['payload'] = $normalizedPayload;
                    }

                    if ($changes === []) {
                        continue;
                    }

                    if ($apply) {
                        $transaction->forceFill($changes)->save();
                    }

                    $updated++;
                }
            });

        return $updated;
    }

    private function normalizePaymentIntents(): int
    {
        $updated = 0;

        DB::table('payment_intents')
            ->select(['id', 'metadata'])
            ->whereRaw("cast(metadata as char) like '%legacy_%'")
            ->orderBy('id')
            ->chunkById(100, function ($rows) use (&$updated): void {
                foreach ($rows as $row) {
                    $metadata = $this->decodeJsonObject($row->metadata);
                    $normalized = $this->renameKeysRecursive($metadata, [
                        'legacy_id' => 'source_id',
                        'legacy_payment_id' => 'source_payment_id',
                        'legacy_token' => 'source_token',
                    ]);

                    if ($normalized === $metadata) {
                        continue;
                    }

                    DB::table('payment_intents')->where('id', $row->id)->update([
                        'metadata' => $this->encodeJson($normalized),
                    ]);

                    $updated++;
                }
            });

        return $updated;
    }

    private function normalizeUsers(): int
    {
        $updated = 0;

        DB::table('users')
            ->select(['id', 'username', 'email'])
            ->where(function ($query): void {
                $query->where('username', 'like', 'legacy-user-%')
                    ->orWhere('email', 'like', 'legacy-user-%@users.edugames.invalid');
            })
            ->orderBy('id')
            ->chunkById(200, function ($rows) use (&$updated): void {
                foreach ($rows as $row) {
                    $username = str_starts_with((string) $row->username, 'legacy-user-')
                        ? str_replace('legacy-user-', 'imported-user-', (string) $row->username)
                        : $row->username;
                    $email = str_starts_with((string) $row->email, 'legacy-user-')
                        ? str_replace('legacy-user-', 'imported-user-', (string) $row->email)
                        : $row->email;

                    DB::table('users')->where('id', $row->id)->update([
                        'username' => $username,
                        'email' => $email,
                    ]);

                    $updated++;
                }
            });

        return $updated;
    }

    private function normalizeSupportImport(bool $apply = false): int
    {
        $updated = 0;

        DB::table('support_tickets')
            ->select(['id', 'public_id', 'last_message_at', 'last_user_message_at', 'last_staff_message_at'])
            ->where('public_id', 'like', 'LSPT%')
            ->orderBy('id')
            ->chunkById(100, function ($tickets) use (&$updated, $apply): void {
                $ticketIds = $tickets->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

                if ($ticketIds === []) {
                    return;
                }

                $messages = DB::table('support_messages')
                    ->select(['id', 'ticket_id', 'sender_id', 'sender_role', 'created_at'])
                    ->whereIn('ticket_id', $ticketIds)
                    ->where('type', 'message')
                    ->orderBy('id')
                    ->get();

                $participants = DB::table('support_participants')
                    ->select(['ticket_id', 'user_id', 'last_read_message_id', 'last_read_at', 'last_seen_at', 'last_typing_at'])
                    ->whereIn('ticket_id', $ticketIds)
                    ->get();

                $messageStateByTicket = [];
                $messageStateByTicketUser = [];

                foreach ($messages as $message) {
                    $ticketId = (int) $message->ticket_id;
                    $createdAt = $this->normalizeDateTimeValue($message->created_at);

                    if ($createdAt !== null) {
                        $messageStateByTicket[$ticketId]['last_message_at'] = $this->maxDateTime(
                            $messageStateByTicket[$ticketId]['last_message_at'] ?? null,
                            $createdAt,
                        );

                        if ((string) $message->sender_role === 'user') {
                            $messageStateByTicket[$ticketId]['last_user_message_at'] = $this->maxDateTime(
                                $messageStateByTicket[$ticketId]['last_user_message_at'] ?? null,
                                $createdAt,
                            );
                        } elseif ((string) $message->sender_role !== SupportMessage::ROLE_ASSISTANT) {
                            $messageStateByTicket[$ticketId]['last_staff_message_at'] = $this->maxDateTime(
                                $messageStateByTicket[$ticketId]['last_staff_message_at'] ?? null,
                                $createdAt,
                            );
                        }
                    }

                    if ($message->sender_id !== null) {
                        $messageStateByTicketUser[$ticketId][(int) $message->sender_id] = [
                            'id' => (int) $message->id,
                            'created_at' => $createdAt,
                        ];
                    }
                }

                foreach ($tickets as $ticket) {
                    $ticketId = (int) $ticket->id;
                    $expected = $messageStateByTicket[$ticketId] ?? [];
                    $values = [
                        'last_message_at' => $expected['last_message_at'] ?? null,
                        'last_user_message_at' => $expected['last_user_message_at'] ?? null,
                        'last_staff_message_at' => $expected['last_staff_message_at'] ?? null,
                    ];

                    if (
                        $this->normalizeDateTimeValue($ticket->last_message_at) === $values['last_message_at']
                        && $this->normalizeDateTimeValue($ticket->last_user_message_at) === $values['last_user_message_at']
                        && $this->normalizeDateTimeValue($ticket->last_staff_message_at) === $values['last_staff_message_at']
                    ) {
                        continue;
                    }

                    if ($apply) {
                        DB::table('support_tickets')->where('id', $ticketId)->update($values);
                    }

                    $updated++;
                }

                foreach ($participants as $participant) {
                    $expected = $messageStateByTicketUser[(int) $participant->ticket_id][(int) $participant->user_id] ?? null;
                    $expectedMessageId = $expected['id'] ?? null;
                    $expectedSeenAt = $expected['created_at'] ?? null;

                    if (
                        $this->nullableIntValue($participant->last_read_message_id) === $expectedMessageId
                        && $this->normalizeDateTimeValue($participant->last_read_at) === $expectedSeenAt
                        && $this->normalizeDateTimeValue($participant->last_seen_at) === $expectedSeenAt
                        && $this->normalizeDateTimeValue($participant->last_typing_at) === null
                    ) {
                        continue;
                    }

                    if ($apply) {
                        DB::table('support_participants')
                            ->where('ticket_id', (int) $participant->ticket_id)
                            ->where('user_id', (int) $participant->user_id)
                            ->update([
                                'last_read_message_id' => $expectedMessageId,
                                'last_read_at' => $expectedSeenAt,
                                'last_seen_at' => $expectedSeenAt,
                                'last_typing_at' => null,
                            ]);
                    }

                    $updated++;
                }
            });

        return $updated;
    }

    private function count(string $sql): int
    {
        return (int) (DB::selectOne($sql)->c ?? 0);
    }

    private function maxDateTime(?string $left, ?string $right): ?string
    {
        if ($left === null) {
            return $right;
        }

        if ($right === null) {
            return $left;
        }

        return $left >= $right ? $left : $right;
    }

    private function normalizeDateTimeValue(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized === '' ? null : $normalized;
    }

    private function nullableIntValue(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized === '' ? null : (int) $normalized;
    }

    private function normalizeLegacySlug(string $slug, int $id): string
    {
        $base = preg_replace('/^legacy-/i', '', trim($slug)) ?? '';
        $base = Str::slug($base);

        return ($base === '' ? 'content-set' : $base).'-'.$id;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function normalizeContentPayload(array $payload): array
    {
        $payload = $this->renameKeysRecursive($payload, [
            'legacy_media' => 'pending_media_path',
            'legacy_background' => 'pending_background_path',
        ]);

        if (isset($payload['key']) && is_string($payload['key']) && str_starts_with($payload['key'], 'legacy-group-')) {
            $payload['key'] = 'group-'.substr($payload['key'], strlen('legacy-group-'));
        }

        if (isset($payload['group_key']) && is_string($payload['group_key']) && str_starts_with($payload['group_key'], 'legacy-group-')) {
            $payload['group_key'] = 'group-'.substr($payload['group_key'], strlen('legacy-group-'));
        }

        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                $payload[$key] = $this->normalizeContentPayload($value);
            }
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    private function normalizeMediaMetadata(array $metadata): array
    {
        if (($metadata['source'] ?? null) === 'legacy_import') {
            $metadata['source'] = 'import';
        }

        if (isset($metadata['legacy']) && is_array($metadata['legacy'])) {
            $originPath = $metadata['legacy']['path'] ?? null;

            if (is_string($originPath) && trim($originPath) !== '' && ! isset($metadata['origin_path'])) {
                $metadata['origin_path'] = trim($originPath);
            }

            unset($metadata['legacy']);
        }

        return $metadata;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonObject(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (! is_string($value) || trim($value) === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private function encodeJson(array $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param  array<string, mixed>  $value
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private function removeKeysRecursive(array $value, array $keys): array
    {
        foreach ($value as $key => $item) {
            if (in_array($key, $keys, true)) {
                unset($value[$key]);

                continue;
            }

            if (is_array($item)) {
                $value[$key] = $this->removeKeysRecursive($item, $keys);
            }
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $value
     * @param  array<string, string>  $map
     * @return array<string, mixed>
     */
    private function renameKeysRecursive(array $value, array $map): array
    {
        $normalized = [];

        foreach ($value as $key => $item) {
            $targetKey = $map[$key] ?? $key;

            if (is_array($item)) {
                $item = $this->renameKeysRecursive($item, $map);
            }

            $normalized[$targetKey] = $item;
        }

        return $normalized;
    }
}
