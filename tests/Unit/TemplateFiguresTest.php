<?php

use PHPUnit\Framework\TestCase;

/**
 * Templates "Kennzahlen" and "Auslastung": numbers, deltas, ratios, tones.
 */
class TemplateFiguresTest extends TestCase
{
    public function testGermanNumbersAreRead(): void
    {
        $this->assertSame(1240.0, TemplateFigures::number('1.240'));
        $this->assertSame(87.5, TemplateFigures::number('87,5'));
        $this->assertSame(1234567.8, TemplateFigures::number('1.234.567,8'));
        $this->assertSame(3.5, TemplateFigures::number('3.5'));
        $this->assertSame(87.0, TemplateFigures::number('87 %'));
        $this->assertNull(TemplateFigures::number('viele'));
        $this->assertSame(1, TemplateFigures::decimals('87,5'));
        $this->assertSame(0, TemplateFigures::decimals('1.240'));
    }

    public function testKpiDeltaAndTone(): void
    {
        [$visitors, $waiting, $plain] = TemplateFigures::kpis([
            ['label' => 'Besucher', 'value' => '1.240', 'compare_value' => '980', 'compare_label' => 'Vorjahr'],
            ['label' => 'Wartezeit', 'value' => '12', 'unit' => 'Min.', 'compare_value' => '15', 'higher_is_better' => 'false'],
            ['label' => 'Projekte', 'value' => '23'],
        ]);

        $this->assertSame('+27 %', $visitors['delta']);
        $this->assertSame('up', $visitors['trend']);
        $this->assertSame('good', $visitors['tone']);
        $this->assertSame(1240.0, $visitors['number']);

        // less waiting is better: down, but good
        $this->assertSame('−20 %', $waiting['delta']);
        $this->assertSame('good', $waiting['tone']);

        $this->assertNull($plain['delta']);
        $this->assertSame('neutral', $plain['tone']);
    }

    public function testSmallChangesKeepADecimal(): void
    {
        [$kpi] = TemplateFigures::kpis([['label' => 'Quote', 'value' => '105', 'compare_value' => '100']]);
        $this->assertSame('+5 %', $kpi['delta']);

        [$kpi] = TemplateFigures::kpis([['label' => 'Quote', 'value' => '103,5', 'compare_value' => '100']]);
        $this->assertSame('+3,5 %', $kpi['delta']);
    }

    public function testMetersBetweenMinAndMax(): void
    {
        [$workshop, $cafe, $over] = TemplateFigures::meters([
            ['label' => 'Werkstatt', 'value' => '12', 'min' => '0', 'max' => '40', 'unit' => 'Plätze'],
            ['label' => 'Café', 'value' => '38', 'max' => '40', 'display' => 'percent'],
            ['label' => 'Saal', 'value' => '130', 'min' => '20', 'max' => '120'],
        ]);

        $this->assertSame(0.3, $workshop['ratio']);
        $this->assertSame('12 / 40 Plätze', $workshop['text']);
        $this->assertSame('0 Plätze', $workshop['min_text']);
        $this->assertSame('good', $workshop['tone']);

        $this->assertSame('95 %', $cafe['text']);
        $this->assertSame('100 %', $cafe['max_text']);
        $this->assertSame('alert', $cafe['tone']);

        // above max is shown as full
        $this->assertSame(1.0, $over['ratio']);
    }

    public function testToneScales(): void
    {
        $this->assertSame('good', TemplateFigures::tone(0.69, 'load'));
        $this->assertSame('warn', TemplateFigures::tone(0.7, 'load'));
        $this->assertSame('alert', TemplateFigures::tone(0.9, 'load'));
        $this->assertSame('accent', TemplateFigures::tone(0.9, 'progress'));
        $this->assertSame('good', TemplateFigures::tone(1.0, 'progress'));
        $this->assertSame('accent', TemplateFigures::tone(1.0, 'neutral'));
    }

    public function testEmptyRowsAreSkippedAndCountsLimited(): void
    {
        $rows = array_fill(0, 10, ['label' => 'A', 'value' => '1', 'max' => '2']);
        $rows[] = ['label' => '', 'value' => ''];

        $this->assertCount(6, TemplateFigures::kpis($rows));
        $this->assertCount(8, TemplateFigures::meters($rows));
    }
}
