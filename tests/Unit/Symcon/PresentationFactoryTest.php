<?php

declare(strict_types=1);

namespace JuControl\Tests\Unit\Symcon;

use JuControl\Symcon\PresentationFactory;
use JuControl\Symcon\VariableCatalog;
use PHPUnit\Framework\TestCase;

final class PresentationFactoryTest extends TestCase
{
    public function testSwitchPresentation(): void
    {
        $definition = VariableCatalog::byIdent('waterStop');
        $this->assertNotNull($definition);

        $presentation = PresentationFactory::build($definition, static fn (string $text): string => $text);

        $this->assertSame(['PRESENTATION' => VARIABLE_PRESENTATION_SWITCH], $presentation);
    }

    public function testSliderUsesRangeAndTranslatedSuffix(): void
    {
        $definition = VariableCatalog::byIdent('wsSleepModeDuration');
        $this->assertNotNull($definition);
        $translated = [];

        $presentation = PresentationFactory::build($definition, static function (string $text) use (&$translated): string {
            $translated[] = $text;

            return 'T' . $text;
        });

        $this->assertSame(VARIABLE_PRESENTATION_SLIDER, $presentation['PRESENTATION']);
        $this->assertSame(1, $presentation['MIN']);
        $this->assertSame(10, $presentation['MAX']);
        $this->assertSame(1, $presentation['STEP_SIZE']);
        $this->assertSame('T hours', $presentation['SUFFIX']);
        $this->assertSame([' hours'], $translated);
    }

    public function testEnumerationOptionsAreTranslatedAndKeepValues(): void
    {
        $definition = VariableCatalog::byIdent('activeScene');
        $this->assertNotNull($definition);

        $presentation = PresentationFactory::build($definition, static fn (string $text): string => strtoupper($text));

        $this->assertSame(VARIABLE_PRESENTATION_ENUMERATION, $presentation['PRESENTATION']);
        $this->assertIsString($presentation['OPTIONS']);
        $options = json_decode($presentation['OPTIONS'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(5, $options);
        $this->assertSame(0, $options[0]['Value']);
        $this->assertSame('NORMAL MODE', $options[0]['Caption']);
    }

    public function testBooleanYesNoEnumerationUsesBooleanValues(): void
    {
        $definition = VariableCatalog::byIdent('hasEmergencySupply');
        $this->assertNotNull($definition);

        $presentation = PresentationFactory::build($definition, static fn (string $text): string => $text);

        $this->assertIsString($presentation['OPTIONS']);
        $options = json_decode($presentation['OPTIONS'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(false, $options[0]['Value']);
        $this->assertSame(true, $options[1]['Value']);
    }

    public function testDateTimeAndValuePresentations(): void
    {
        $date = PresentationFactory::build(VariableCatalog::byIdent('InstallationDate'), static fn (string $text): string => $text);
        $this->assertSame(['PRESENTATION' => VARIABLE_PRESENTATION_DATE_TIME], $date);

        $value = PresentationFactory::build(VariableCatalog::byIdent('inputHardness'), static fn (string $text): string => $text);
        $this->assertSame(VARIABLE_PRESENTATION_VALUE_PRESENTATION, $value['PRESENTATION']);
        $this->assertSame(' °dH', $value['SUFFIX']);
        $this->assertSame(1, $value['DIGITS']);
    }
}
