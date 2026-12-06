<?php

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;
use SensitiveParameter;
use UnexpectedValueException;

final class FinanceExpenseResponse
{
    public const STATUSES = ['SUBMITTED', 'UNDER_REVIEW', 'RETURNED', 'REJECTED', 'CANCELLED'];

    public const FUTURE_STATUSES = ['APPROVED', 'POSTED', 'VOUCHER_CREATED', 'PAID', 'REVERSED'];

    public static function detail(#[SensitiveParameter] array $body, string $id, bool $write): array
    {
        $data = $body['data'] ?? null;
        if (! is_array($data) || array_is_list($data)
            || ($data['fleet_transaction_id'] ?? null) !== $id
            || ($data['cost_center_code'] ?? null) !== 'FLEET-01'
            || ! self::reference($data['finance_reference'] ?? null)
            || ! self::integer($data['current_revision'] ?? null)
            || ! in_array($data['status'] ?? null, self::STATUSES, true)
            || ! is_string($data['total_amount'] ?? null) || ! preg_match('/\A[0-9]{1,10}\.[0-9]{2}\z/', $data['total_amount'])
            || ! self::timestamp($data['created_at'] ?? null) || ! self::timestamp($data['updated_at'] ?? null)
            || $data['created_at'] > $data['updated_at']
            || ($write ? ! is_bool($body['duplicate'] ?? null) : array_key_exists('duplicate', $body))) {
            self::invalid();
        }
        foreach (['review_remarks', 'rejection_reason', 'cancellation_reason'] as $field) {
            self::nullableText($data, $field);
        }
        foreach (['journal_entry_number', 'voucher_number', 'payment_reference', 'paid_at'] as $field) {
            if (! array_key_exists($field, $data) || $data[$field] !== null) {
                self::invalid();
            }
        }

        $revisions = self::items($data['revisions'] ?? null, 1000);
        if (count($revisions) !== $data['current_revision']) {
            self::invalid();
        }
        $indexed = [];
        foreach ($revisions as $row) {
            $revision = $row['revision'] ?? null;
            if (! self::integer($revision) || $revision > $data['current_revision'] || isset($indexed[$revision])
                || ! self::reference($row['status'] ?? null)
                || (($row['status'] === 'CURRENT') !== ($revision === $data['current_revision']))
                || ! self::timestamp($row['accepted_at'] ?? null) || $row['accepted_at'] > $data['updated_at']
                || ! self::checksum($row['payload_fingerprint'] ?? null) || ! self::checksum($row['evidence_sha256'] ?? null)) {
                self::invalid();
            }
            $indexed[$revision] = array_intersect_key($row, array_flip(['revision', 'status', 'accepted_at', 'payload_fingerprint', 'evidence_sha256']));
        }
        ksort($indexed);
        $acceptedAt = $data['created_at'];
        foreach ($indexed as $item) {
            if ($item['accepted_at'] < $acceptedAt) {
                self::invalid();
            }
            $acceptedAt = $item['accepted_at'];
        }

        $sequence = 0;
        $revision = 0;
        $at = $data['created_at'];
        $history = [];
        foreach (self::items($data['status_history'] ?? null, 5000) as $row) {
            if (! self::integer($row['sequence'] ?? null) || $row['sequence'] <= $sequence
                || ! self::integer($row['revision'] ?? null) || ! isset($indexed[$row['revision']]) || $row['revision'] < $revision
                || ! in_array($row['status'] ?? null, self::STATUSES, true)
                || ! in_array($row['by'] ?? null, ['FLEET_API', 'FINANCE'], true)
                || ! self::timestamp($row['at'] ?? null) || $row['at'] < $at || $row['at'] > $data['updated_at']) {
                self::invalid();
            }
            self::nullableText($row, 'remarks');
            $sequence = $row['sequence'];
            $revision = $row['revision'];
            $at = $row['at'];
            $entry = array_intersect_key($row, array_flip(['sequence', 'revision', 'status', 'by', 'at', 'remarks']));
            ksort($entry);
            $history[] = $entry;
        }
        if ($revision !== $data['current_revision'] || ($history[array_key_last($history)]['status'] ?? null) !== $data['status']) {
            self::invalid();
        }

        $result = array_intersect_key($data, array_flip(['fleet_transaction_id', 'finance_reference', 'current_revision', 'status',
            'cost_center_code', 'total_amount', 'review_remarks', 'rejection_reason', 'cancellation_reason', 'created_at', 'updated_at']));
        ksort($result);
        foreach ($indexed as &$item) {
            ksort($item);
        }

        return $result + ['revisions' => $indexed, 'status_history' => $history];
    }

    public static function page(#[SensitiveParameter] array $body, int $limit): array
    {
        $items = self::items($body['data'] ?? null, $limit);
        $meta = $body['meta'] ?? null;
        if (! is_array($meta) || ($meta['limit'] ?? null) !== $limit || ! array_key_exists('next_cursor', $meta)
            || ($meta['next_cursor'] !== null && (! is_string($meta['next_cursor']) || $meta['next_cursor'] === ''
                || strlen($meta['next_cursor']) > 4096 || preg_match('/[\x00-\x1f\x7f]/', $meta['next_cursor'])))) {
            self::invalid();
        }
        foreach ($items as $row) {
            if (! self::reference($row['fleet_transaction_id'] ?? null, 64)
                || ! in_array($row['status'] ?? null, [...self::STATUSES, ...self::FUTURE_STATUSES], true)
                || (isset($row['updated_at']) && ! self::timestamp($row['updated_at']))) {
                self::invalid();
            }
        }

        return ['items' => $items, 'next' => $meta['next_cursor']];
    }

    public static function timestamp(mixed $value): bool
    {
        if (! is_string($value) || ! preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{3}Z\z/', $value)) {
            return false;
        }
        $format = 'Y-m-d\TH:i:s.v\Z';

        return ($parsed = DateTimeImmutable::createFromFormat('!'.$format, $value, new DateTimeZone('UTC'))) !== false && $parsed->format($format) === $value
            && substr($value, 0, 4) !== '0000';
    }

    public static function reference(mixed $value, int $max = 100): bool
    {
        return is_string($value) && strlen($value) <= $max && preg_match('/\A[A-Za-z0-9._-]+\z/', $value) === 1;
    }

    private static function nullableText(array $data, string $key): void
    {
        if (! array_key_exists($key, $data)
            || ($data[$key] !== null && (! is_string($data[$key]) || mb_strlen($data[$key]) > 4000))) {
            self::invalid();
        }
    }

    private static function checksum(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{64}\z/', $value) === 1;
    }

    private static function integer(mixed $value): bool
    {
        return is_int($value) && $value > 0 && $value <= 2_147_483_647;
    }

    private static function items(mixed $value, int $max): array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > $max) {
            self::invalid();
        }
        foreach ($value as $row) {
            if (! is_array($row) || array_is_list($row)) {
                self::invalid();
            }
        }

        return $value;
    }

    private static function invalid(): never
    {
        throw new UnexpectedValueException('Invalid Finance expense response.');
    }
}
