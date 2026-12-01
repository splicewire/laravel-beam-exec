<?php

namespace Splicewire\Beam\Exec\Tests\Config;

use Schemastud\DataSchemas\Migration\AcceptanceGate;
use Splicewire\Beam\Config\ConfigSectionCoverage;
use Splicewire\Beam\Config\ConfigSectionDeclarations;
use Splicewire\Beam\Config\ConfigSectionRegistry;
use Splicewire\Beam\Config\ConfigSectionSchema;
use Splicewire\Beam\Config\RegisteredConfigSection;
use Splicewire\Beam\Enums\ConfigEffect;
use Splicewire\Beam\Enums\ConfigTier;
use Splicewire\Beam\Exec\Config\BeamExecSection;

/**
 * The `beam.exec` Config Section (ticket 13, ADR-0245): BeamExecServiceProvider registers it, the declaration
 * covers every key of the shipped config/beam/exec.php, that default validates through the data-schemas
 * AcceptanceGate against the generated (nested) section schema, and every key — the flat `cards`,
 * `scenario_portfolio`, `doctor_posture_ttl` plus the nested posture/projection leaves — is declared
 * Host-tier / Deploy-effect with a clean declarations walk (no secret keys in this section).
 *
 * Runs under the base {@see \Splicewire\Beam\Exec\Tests\TestCase}, whose realm harness already boots the
 * data-schemas, frame and beam-ux providers, so {@see ConfigSectionSchema::for()} resolves the `Generator`
 * it builds the section schema from without a hand-bind.
 *
 * Coverage + acceptance run against the package's OWN shipped defaults, loaded from the file, NOT
 * `config('beam.exec')`, so a harness runtime override cannot mask the contract this certifies.
 */

/**
 * The package's shipped default config — the contract this section must cover and accept, independent of any
 * harness runtime override. Re-required per call so each test gets a fresh array.
 *
 * @return array<string, mixed>
 */
function execDefaults(): array
{
    return require dirname(__DIR__, 2).'/config/beam/exec.php';
}

it('registers beam.exec from the package service provider', function () {
    $entry = app(ConfigSectionRegistry::class)->get('beam.exec');

    expect($entry)->toBeInstanceOf(RegisteredConfigSection::class);
    expect($entry->section)->toBe(BeamExecSection::class);
    expect($entry->owner)->toBe('splicewire/laravel-beam-exec');

    // The registered package-tier defaults file must resolve to this package's OWN shipped config, so a
    // wrong packageFile cannot pass unnoticed behind an acceptance gate run against the defaults. Compare the
    // resolved real path with this package's config path, not merely the suffix.
    expect($entry->packageFile)->not->toBeNull();
    expect(is_file($entry->packageFile))->toBeTrue();
    expect(realpath($entry->packageFile))->toBe(realpath(dirname(__DIR__, 2).'/config/beam/exec.php'));
});

it('covers every key of the package default config', function () {
    $uncovered = ConfigSectionCoverage::uncovered(BeamExecSection::class, execDefaults());

    expect($uncovered)->toBe([]);
});

it('validates the package default config through the acceptance gate', function () {
    $schema = app(ConfigSectionSchema::class)->for(BeamExecSection::class);

    expect(app(AcceptanceGate::class)->accepts(execDefaults(), $schema))->toBeTrue();
});

it('declares every key Host-tier / Deploy-effect with a clean declarations walk', function () {
    // Assert the RESOLVED declaration of every shipped LEAF explicitly, as pointer => enum maps so a
    // mismatch names the offending key. posture and projection are nested container keys, so the walk
    // targets the leaf segment-paths rather than top-level keys. findings() === [] alone would still pass
    // if a non-secret key silently changed ceiling or effect, so this locks the Host / Deploy contract
    // per leaf.
    $leaves = [
        'cards' => ['cards'],
        'posture.doctor' => ['posture', 'doctor'],
        'scenario_portfolio' => ['scenario_portfolio'],
        'projection.horizon_months' => ['projection', 'horizon_months'],
        'projection.portfolio' => ['projection', 'portfolio'],
        'projection.churn_rate' => ['projection', 'churn_rate'],
        'projection.expansion_rate' => ['projection', 'expansion_rate'],
        'projection.growth_rate' => ['projection', 'growth_rate'],
        'projection.price_changes' => ['projection', 'price_changes'],
        'projection.new_logo_recurring_usd' => ['projection', 'new_logo_recurring_usd'],
        'projection.new_logo_plan' => ['projection', 'new_logo_plan'],
        'doctor_posture_ttl' => ['doctor_posture_ttl'],
    ];

    $ceilings = array_map(
        fn (array $segments): ConfigTier => BeamExecSection::keyDeclaration($segments)->ceiling,
        $leaves,
    );
    $effects = array_map(
        fn (array $segments): ConfigEffect => BeamExecSection::keyDeclaration($segments)->effect,
        $leaves,
    );

    expect($ceilings)->toBe(array_fill_keys(array_keys($leaves), ConfigTier::Host));
    expect($effects)->toBe(array_fill_keys(array_keys($leaves), ConfigEffect::Deploy));

    // The declarations walk is also clean: Host ceiling never admits the operator tier and this section
    // carries no secret keys, so no misdeclaration finding (secret-open-to-operator / secret-in-list / …).
    expect(ConfigSectionDeclarations::findings(BeamExecSection::class))->toBe([]);
});

it('types the portfolio, plan and new-logo price keys honestly: null or their type, never junk', function () {
    // cs13ex: these four were declared `mixed`, so the generated schema did not say what a host may set. The
    // readers (BoardLensResolver) take a portfolio id or plan key as a non-empty string and the price as a float,
    // with null as "not set" for each, so the declaration now says exactly that.
    $schema = app(ConfigSectionSchema::class)->for(BeamExecSection::class);
    $gate = app(AcceptanceGate::class);

    $with = function (array $path, mixed $value): array {
        $config = execDefaults();
        $node = &$config;
        foreach ($path as $segment) {
            $node = &$node[$segment];
        }
        $node = $value;

        return $config;
    };

    $strings = [
        'scenario_portfolio' => ['scenario_portfolio'],
        'projection.portfolio' => ['projection', 'portfolio'],
        'projection.new_logo_plan' => ['projection', 'new_logo_plan'],
    ];

    foreach ($strings as $label => $path) {
        expect($gate->accepts($with($path, null), $schema))->toBeTrue("{$label} accepts null");
        expect($gate->accepts($with($path, 'growth'), $schema))->toBeTrue("{$label} accepts a string");

        foreach (['int' => 42, 'float' => 1.5, 'list' => ['growth'], 'true' => true, 'false' => false] as $kind => $junk) {
            expect($gate->accepts($with($path, $junk), $schema))->toBeFalse("{$label} refuses {$kind}");
        }
    }

    // The price is a float. A JSON number covers both 99.0 and an int 99 (the reader casts with (float)), so an
    // override written either way passes; text, lists and booleans do not.
    $price = ['projection', 'new_logo_recurring_usd'];
    foreach (['null' => null, '99.0' => 99.0, 'int 99' => 99, '0.0' => 0.0, '12.5' => 12.5] as $kind => $value) {
        expect($gate->accepts($with($price, $value), $schema))->toBeTrue("projection.new_logo_recurring_usd accepts {$kind}");
    }
    foreach (['text' => 'ninety-nine', 'list' => [99.0], 'true' => true, 'false' => false] as $kind => $junk) {
        expect($gate->accepts($with($price, $junk), $schema))->toBeFalse("projection.new_logo_recurring_usd refuses {$kind}");
    }
});
