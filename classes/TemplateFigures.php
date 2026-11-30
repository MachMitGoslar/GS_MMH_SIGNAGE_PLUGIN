<?php

/**
 * Figures for the templates "Kennzahlen" (KPI cards with an optional
 * comparison) and "Auslastung" (bars or gauges between min and max).
 *
 * Everything the player needs is calculated here – percentages, deltas,
 * colour tones – so the rules are testable and the player only draws and
 * animates.
 */
class TemplateFigures
{
    public const MAX_KPIS = 6;
    public const MAX_METERS = 8;

    /**
     * Load scale ("Auslastung"): up to WARN it is fine, up to ALERT it gets
     * tight, above it is (almost) full.
     */
    public const WARN = 0.7;
    public const ALERT = 0.9;

    /**
     * KPI cards.
     *
     * @param iterable<mixed> $rows structure rows (Kirby StructureObject or arrays)
     * @return array<int, array<string, mixed>>
     */
    public static function kpis(iterable $rows): array
    {
        $kpis = [];

        foreach ($rows as $row) {
            $row = self::row($row);
            $label = trim((string) ($row['label'] ?? ''));
            $value = trim((string) ($row['value'] ?? ''));

            if ($value === '' && $label === '') {
                continue;
            }

            $compareValue = trim((string) ($row['compare_value'] ?? ''));
            $higherIsBetter = !in_array(strtolower(trim((string) ($row['higher_is_better'] ?? 'true'))), ['false', '0'], true);

            $kpi = [
                'label' => $label,
                'value' => $value,
                'number' => self::number($value),
                'decimals' => self::decimals($value),
                'unit' => trim((string) ($row['unit'] ?? '')),
                'compare_label' => trim((string) ($row['compare_label'] ?? '')),
                'compare_value' => $compareValue,
                'delta' => null,
                'trend' => null,
                'tone' => 'neutral',
            ];

            $current = $kpi['number'];
            $reference = self::number($compareValue);

            if ($current !== null && $reference !== null && $reference != 0.0) {
                $change = ($current - $reference) / abs($reference) * 100;
                $rounded = round($change, abs($change) < 10 ? 1 : 0);
                $kpi['delta'] = ($rounded > 0 ? '+' : ($rounded < 0 ? '−' : '±'))
                    . self::format(abs($rounded), abs($change) < 10 && $rounded != round($rounded) ? 1 : 0) . ' %';
                $kpi['trend'] = $rounded > 0 ? 'up' : ($rounded < 0 ? 'down' : 'flat');
                $kpi['tone'] = match (true) {
                    $rounded == 0.0 => 'neutral',
                    ($rounded > 0) === $higherIsBetter => 'good',
                    default => 'bad',
                };
            }

            $kpis[] = $kpi;
        }

        return array_slice($kpis, 0, self::MAX_KPIS);
    }

    /**
     * Bars / gauges.
     *
     * @param iterable<mixed> $rows structure rows
     * @param string $scale load (full = red) | progress (full = green) | neutral
     * @return array<int, array<string, mixed>>
     */
    public static function meters(iterable $rows, string $scale = 'load'): array
    {
        $meters = [];

        foreach ($rows as $row) {
            $row = self::row($row);
            $label = trim((string) ($row['label'] ?? ''));
            $value = self::number((string) ($row['value'] ?? ''));

            if ($label === '' && $value === null) {
                continue;
            }

            $min = self::number((string) ($row['min'] ?? '')) ?? 0.0;
            $max = self::number((string) ($row['max'] ?? '')) ?? 100.0;
            if ($max <= $min) {
                $max = $min + 1;
            }

            $value ??= $min;
            $ratio = max(0.0, min(1.0, ($value - $min) / ($max - $min)));
            $unit = trim((string) ($row['unit'] ?? ''));
            $percent = (int) round($ratio * 100);
            $display = trim((string) ($row['display'] ?? '')) === 'percent' ? 'percent' : 'absolute';

            $meters[] = [
                'label' => $label,
                'value' => $value,
                'min' => $min,
                'max' => $max,
                'ratio' => round($ratio, 4),
                'percent' => $percent,
                'unit' => $unit,
                'display' => $display,
                'value_text' => $display === 'percent' ? $percent . ' %' : self::format($value),
                'text' => $display === 'percent'
                    ? $percent . ' %'
                    : self::format($value) . ' / ' . self::format($max) . ($unit !== '' ? ' ' . $unit : ''),
                'min_text' => $display === 'percent' ? '0 %' : self::format($min) . ($unit !== '' ? ' ' . $unit : ''),
                'max_text' => $display === 'percent' ? '100 %' : self::format($max) . ($unit !== '' ? ' ' . $unit : ''),
                'tone' => self::tone($ratio, $scale),
            ];
        }

        return array_slice($meters, 0, self::MAX_METERS);
    }

    public static function tone(float $ratio, string $scale): string
    {
        return match ($scale) {
            'progress' => $ratio >= 1.0 ? 'good' : 'accent',
            'neutral' => 'accent',
            default => match (true) {
                $ratio >= self::ALERT => 'alert',
                $ratio >= self::WARN => 'warn',
                default => 'good',
            },
        };
    }

    /**
     * German or plain number from free text ("1.240", "3,5", "87 %", "1240").
     */
    public static function number(string $text): ?float
    {
        $text = trim(str_replace(["\u{2212}", ' ', "\u{00a0}", '%', '€'], ['-', '', '', '', ''], $text));
        if ($text === '' || !preg_match('/^-?[\d.,]+$/', $text)) {
            return null;
        }

        if (str_contains($text, ',')) {
            // German: dots group thousands, the comma is the decimal mark
            $text = str_replace(['.', ','], ['', '.'], $text);
        } elseif (preg_match('/^-?\d{1,3}(\.\d{3})+$/', $text)) {
            $text = str_replace('.', '', $text);
        }

        return is_numeric($text) ? (float) $text : null;
    }

    /**
     * Decimal places written in a value ("3,5" → 1), used for the count-up.
     */
    public static function decimals(string $text): int
    {
        return preg_match('/,(\d+)\s*\D*$/', trim($text), $m) ? strlen($m[1]) : 0;
    }

    public static function format(float $number, ?int $decimals = null): string
    {
        $decimals ??= floor($number) == $number ? 0 : 1;

        return number_format($number, $decimals, ',', '.');
    }

    /**
     * @param mixed $row
     * @return array<string, mixed>
     */
    private static function row($row): array
    {
        if (is_array($row)) {
            return $row;
        }

        if (is_object($row) && method_exists($row, 'content')) {
            return $row->content()->toArray();
        }

        return [];
    }
}
