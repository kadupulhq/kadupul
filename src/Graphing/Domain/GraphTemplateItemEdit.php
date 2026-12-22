<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/**
 * Validated payload for creating or updating a Graph Template item.
 */
final readonly class GraphTemplateItemEdit
{
    public const int ID_MAX = 4294967295;
    public const int OPTION_ID_MAX = 16777215;

    public function __construct(
        public int $graphTypeId,
        public int $taskItemId,
        public int $colorId,
        public string $alpha,
        public int $consolidationFunctionId,
        public int $cdefId,
        public int $vdefId,
        public bool $shift,
        public string $value,
        public int $gprintId,
        public string $textAlign,
        public string $textFormat,
        public bool $hardReturn,
        public string $lineWidth,
        public string $dashes,
        public string $dashOffset,
    ) {}

    /**
     * @param array<string, mixed> $data
     * @throws GraphTemplateRejected
     */
    public static function fromArray(array $data): self
    {
        $graphTypeId = self::int($data['graph_type_id'] ?? null, 1, 255, 'graph_type_id');
        $taskItemId = self::int($data['task_item_id'] ?? 0, 0, self::ID_MAX, 'task_item_id');
        $colorId = self::int($data['color_id'] ?? 0, 0, self::OPTION_ID_MAX, 'color_id');
        $alpha = self::text($data['alpha'] ?? 'FF', 'alpha');
        if ($alpha !== '' && preg_match('/\A[a-fA-F0-9]{2}\z/D', $alpha) !== 1) {
            throw new GraphTemplateRejected('Enter a valid value.', [], 'alpha');
        }
        $consolidation = self::int($data['consolidation_function_id'] ?? 1, 0, 255, 'consolidation_function_id');
        $cdefId = self::int($data['cdef_id'] ?? 0, 0, self::OPTION_ID_MAX, 'cdef_id');
        $vdefId = self::int($data['vdef_id'] ?? 0, 0, self::OPTION_ID_MAX, 'vdef_id');
        $shift = ($data['shift'] ?? false) === true;
        $value = self::text($data['value'] ?? '', 'value', 255);
        if ($value !== '' && ($graphTypeId === 30 || ($shift && in_array($graphTypeId, [4, 5, 6, 7, 8, 20], true)))
            && preg_match('/\A[+-]?(?:[0-9]+(?:\.[0-9]*)?|[0-9]*\.[0-9]+)(?:[eE][+-]?[0-9]+)?\z/D', $value) !== 1) {
            throw new GraphTemplateRejected('Enter a valid value.', [], 'value');
        }
        $gprintId = self::int($data['gprint_id'] ?? 0, 0, self::OPTION_ID_MAX, 'gprint_id');
        $textAlign = self::text($data['textalign'] ?? '', 'textalign', 10);
        if ($textAlign !== '' && preg_match('/\A[a-z]+\z/D', $textAlign) !== 1) {
            throw new GraphTemplateRejected('Choose one of the offered values.', [], 'textalign');
        }
        $textFormat = self::text($data['text_format'] ?? '', 'text_format', 255);
        $hardReturn = ($data['hard_return'] ?? false) === true;
        $rawWidth = self::text($data['line_width'] ?? '', 'line_width', 5);
        if ($rawWidth !== '' && preg_match('/\A(?:[0-9]+[\.,0-9]+|[0-9]+)\z/D', $rawWidth) !== 1) {
            throw new GraphTemplateRejected('Enter a valid value.', [], 'line_width');
        }
        $lineWidth = match ($graphTypeId) {
            4 => '1.00',
            5 => '2.00',
            6 => '3.00',
            20 => $rawWidth !== '' ? str_replace(',', '.', $rawWidth) : '1.00',
            default => '0.00',
        };
        if ($graphTypeId === 20 && (!is_numeric($lineWidth) || (float) $lineWidth <= 0.0 || (float) $lineWidth > 99.99)) {
            throw new GraphTemplateRejected('Enter a valid value.', [], 'line_width');
        }
        $dashes = self::text($data['dashes'] ?? '', 'dashes', 20);
        if ($dashes !== '' && preg_match('/\A[0-9]+(?:\.[0-9]+)?(?:,[0-9]+(?:\.[0-9]+)?)*\z/D', $dashes) !== 1) {
            throw new GraphTemplateRejected('Enter a valid value.', [], 'dashes');
        }
        $dashOffset = self::text($data['dash_offset'] ?? '', 'dash_offset', 4);
        if ($dashOffset !== '' && preg_match('/\A[0-9]+\z/D', $dashOffset) !== 1) {
            throw new GraphTemplateRejected('Enter a valid value.', [], 'dash_offset');
        }

        return new self(
            $graphTypeId,
            $taskItemId,
            $colorId,
            strtoupper($alpha),
            $consolidation,
            $cdefId,
            $vdefId,
            $shift,
            $value,
            $gprintId,
            $textAlign,
            $textFormat,
            $hardReturn,
            $lineWidth,
            $dashes,
            $dashOffset,
        );
    }

    /** @return array<string, int|string|bool> */
    public function toArray(): array
    {
        return [
            'graph_type_id' => $this->graphTypeId,
            'task_item_id' => $this->taskItemId,
            'color_id' => $this->colorId,
            'alpha' => $this->alpha,
            'consolidation_function_id' => $this->consolidationFunctionId,
            'cdef_id' => $this->cdefId,
            'vdef_id' => $this->vdefId,
            'shift' => $this->shift,
            'value' => $this->value,
            'gprint_id' => $this->gprintId,
            'textalign' => $this->textAlign,
            'text_format' => $this->textFormat,
            'hard_return' => $this->hardReturn,
            'line_width' => $this->lineWidth,
            'dashes' => $this->dashes,
            'dash_offset' => $this->dashOffset,
        ];
    }

    private static function int(mixed $raw, int $min, int $max, string $field): int
    {
        if (is_int($raw)) {
            $value = $raw;
        } elseif (is_string($raw) && $raw === '') {
            $value = 0;
        } elseif (is_string($raw) && preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/D', $raw) === 1) {
            $value = (int) $raw;
        } else {
            throw new GraphTemplateRejected('Choose one of the offered values.', [], $field);
        }
        if ($value < $min || $value > $max) {
            throw new GraphTemplateRejected('Choose one of the offered values.', [], $field);
        }

        return $value;
    }

    private static function text(mixed $raw, string $field, int $maxLength = 255): string
    {
        if (!is_string($raw) || preg_match('/[\r\n\0]/', $raw) === 1 || !mb_check_encoding($raw, 'UTF-8')) {
            throw new GraphTemplateRejected('Enter single-line text.', [], $field);
        }
        if (mb_strlen($raw, 'UTF-8') > $maxLength) {
            throw new GraphTemplateRejected('Enter at most %count% characters.', ['%count%' => (string) $maxLength], $field);
        }

        return $raw;
    }
}
