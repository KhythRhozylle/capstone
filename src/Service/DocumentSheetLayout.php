<?php

namespace App\Service;

use App\Entity\OfficeDocumentColumn;

/**
 * Orders the register's fixed fields and custom columns left to right.
 * A custom column sits immediately right of the header it was added from, and
 * columns that predate positions (no anchor) keep following the last fixed field.
 */
final class DocumentSheetLayout
{
    public const FIELDS = ['campus' => 'Campus', 'particular' => 'Particular', 'amount' => 'Amount (PHP)', 'receivedAt' => 'Date received', 'receivedBy' => 'Received by', 'releasedAt' => 'Date released', 'releasedBy' => 'Released by', 'status' => 'Status'];
    private const LEGACY_ANCHOR = 'status';

    /**
     * @param iterable<OfficeDocumentColumn> $columns
     *
     * @return list<array{key: string, field: ?string, column: ?OfficeDocumentColumn}>
     */
    public function order(iterable $columns): array
    {
        $children = [];
        $legacy = [];
        $known = array_fill_keys(array_keys(self::FIELDS), true);
        $all = [];
        foreach ($columns as $column) {
            $all[$column->getKey()] = $column;
            $known[$column->getKey()] = true;
        }
        foreach ($all as $column) {
            $anchor = $column->getAfterKey();
            if (null === $anchor || !isset($known[$anchor])) {
                $legacy[] = $column;
            } else {
                $children[$anchor][] = $column;
            }
        }
        // The newest column added from a header sits right beside it, ahead of older ones.
        foreach ($children as &$siblings) {
            usort($siblings, static fn (OfficeDocumentColumn $a, OfficeDocumentColumn $b): int => $b->getId() <=> $a->getId());
        }
        unset($siblings);
        usort($legacy, static fn (OfficeDocumentColumn $a, OfficeDocumentColumn $b): int => $a->getId() <=> $b->getId());

        $result = [];
        $emitted = [];
        $emit = function (string $key, ?string $field, ?OfficeDocumentColumn $column) use (&$emit, &$result, &$emitted, $children, $legacy): void {
            if (isset($emitted[$key])) {
                return;
            }
            $emitted[$key] = true;
            $result[] = ['key' => $key, 'field' => $field, 'column' => $column];
            foreach ($children[$key] ?? [] as $child) {
                $emit($child->getKey(), null, $child);
            }
            if (self::LEGACY_ANCHOR === $key) {
                foreach ($legacy as $old) {
                    $emit($old->getKey(), null, $old);
                }
            }
        };
        foreach (array_keys(self::FIELDS) as $field) {
            $emit($field, $field, null);
        }

        return $result;
    }
}
