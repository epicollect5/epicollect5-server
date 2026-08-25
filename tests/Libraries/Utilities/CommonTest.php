<?php

namespace Tests\Libraries\Utilities;

use ec5\Libraries\Generators\ProjectDefinitionGenerator;
use ec5\Libraries\Utilities\Common;
use ec5\Libraries\Utilities\Generators;
use ec5\Traits\Assertions;
use Tests\TestCase;

class CommonTest extends TestCase
{
    use Assertions;

    public function setUp(): void
    {
        parent::setUp();
    }

    public function test_filename_should_be_within_system_length()
    {
        $systemMaxLength = 255;
        $form_prefix = 'form';
        $form_index = rand(1, 5);
        $branch_prefix = 'branch';
        $branch_index = rand(1, 300);

        //form name with length 50 (max)
        $formName = 'Far far away, behind the word mountains, far from.';

        //form name with length 255 (max)
        $branchName = 'Far far away, behind the word mountains, far from the countries Vokalia and Consonantia, there live the blind texts. Separated they live in Bookmarksgrove right at the coast of the Semantics, a large language ocean. A small river named Duden flows by the';

        //generate filename (protected method, via reflection)
        $generatedFilename = Common::generateFilename($form_prefix . '-' . $form_index, $formName);
        //should return true
        $this->assertTrue(strlen($generatedFilename) < $systemMaxLength);

        //generate filename (protected method, via reflection)
        $generatedFilename = Common::generateFilename($branch_prefix . '-' . $branch_index, $branchName);
        //should return true
        $this->assertTrue(strlen($generatedFilename) < $systemMaxLength);

        //form name with length 50 (max)
        $formName = 'Person';

        //form name with length 255 (max)
        $branchName = 'Family Members';

        //generate filename (protected method, via reflection)
        $generatedFilename = Common::generateFilename($form_prefix . '-' . $form_index, $formName);
        //should return true
        $this->assertTrue(strlen($generatedFilename) < $systemMaxLength);

        //generate filename (protected method, via reflection)
        $generatedFilename = Common::generateFilename($branch_prefix . '-' . $branch_index, $branchName);
        //should return true
        $this->assertTrue(strlen($generatedFilename) < $systemMaxLength);

    }

    public function test_invalid_timestamp(): void
    {
        $invalidTimestamps = [
            '2021-12-19', // Not a Unix timestamp
            'abc',        // Not a numeric value
            PHP_INT_MAX + 1, // Greater than PHP_INT_MAX
            PHP_INT_MIN - 1, // Less than ~PHP_INT_MAX
        ];

        foreach ($invalidTimestamps as $timestamp) {
            $this->assertFalse(Common::isValidTimestamp($timestamp));
        }
    }

    public function test_valid_timestamp(): void
    {
        $validTimestamps = [
            1639862400, // An example of a valid Unix timestamp (2021-12-19 00:00:00 UTC)
            1609459200, // Another valid Unix timestamp (2021-01-01 00:00:00 UTC)
        ];

        foreach ($validTimestamps as $timestamp) {
            $this->assertTrue(Common::isValidTimestamp($timestamp));
        }
    }

    public function test_replace_ref_in_structure()
    {
        $projectDefinition = ProjectDefinitionGenerator::createProject(1);
        $newRef = Generators::projectRef();
        $existingRef = $projectDefinition['data']['project']['ref'];

        $result = Common::replaceRefInStructure($existingRef, $newRef, $projectDefinition);
        // Assert that the result is an array
        $this->assertIsArray($result);
        // Perform additional assertions
        // For example, you can check if the old ref is replaced with the new ref
        $this->assertStringNotContainsString($existingRef, json_encode($result));
        $this->assertStringContainsString($newRef, json_encode($result));
    }

    public function test_generated_numeric_constraints_stay_within_shared_limits(): void
    {
        $integerConstraints = config('epicollect.limits.numeric_constraints.integer');
        $decimalConstraints = config('epicollect.limits.numeric_constraints.decimal');

        for ($projectIndex = 0; $projectIndex < 10; $projectIndex++) {
            $projectDefinition = ProjectDefinitionGenerator::createProject(3);

            foreach ($projectDefinition['data']['project']['forms'] as $form) {
                $this->assertGeneratedNumericConstraintsWithinBounds(
                    $form['inputs'],
                    $integerConstraints,
                    $decimalConstraints
                );
            }
        }
    }

    private function assertGeneratedNumericConstraintsWithinBounds(
        array $inputs,
        array $integerConstraints,
        array $decimalConstraints
    ): void {
        foreach ($inputs as $input) {
            if ($input['type'] === 'integer') {
                $this->assertIsInt($input['min']);
                $this->assertIsInt($input['max']);
                $this->assertGreaterThanOrEqual($integerConstraints['min'], $input['min']);
                $this->assertLessThanOrEqual($integerConstraints['max'], $input['max']);
                $this->assertTrue($input['min'] <= $input['max']);
            }

            if ($input['type'] === 'decimal') {
                $this->assertMatchesRegularExpression('/^-?(?:\d+(?:\.\d*)?|\.\d+)$/', $input['min']);
                $this->assertMatchesRegularExpression('/^-?(?:\d+(?:\.\d*)?|\.\d+)$/', $input['max']);
                $this->assertNotFalse(filter_var($input['min'], FILTER_VALIDATE_FLOAT));
                $this->assertNotFalse(filter_var($input['max'], FILTER_VALIDATE_FLOAT));
                $this->assertGreaterThanOrEqual($decimalConstraints['min'], (float) $input['min']);
                $this->assertLessThanOrEqual($decimalConstraints['max'], (float) $input['max']);
                $this->assertTrue((float) $input['min'] <= (float) $input['max']);
            }

            if (!empty($input['group'])) {
                $this->assertGeneratedNumericConstraintsWithinBounds(
                    $input['group'],
                    $integerConstraints,
                    $decimalConstraints
                );
            }

            if (!empty($input['branch'])) {
                $this->assertGeneratedNumericConstraintsWithinBounds(
                    $input['branch'],
                    $integerConstraints,
                    $decimalConstraints
                );
            }
        }
    }

    public function test_media_hourly_cache_control_uses_configured_hours(): void
    {
        config()->set('epicollect.media.cache_control.hours', 2);

        $this->assertSame('public, max-age=7200', Common::mediaHourlyCacheControl());
    }

    public function test_media_hourly_cache_control_accepts_one_hour(): void
    {
        config()->set('epicollect.media.cache_control.hours', 1);

        $this->assertSame('public, max-age=3600', Common::mediaHourlyCacheControl());
    }

    public function test_media_hourly_cache_control_defaults_to_24_hours_when_missing(): void
    {
        config()->set('epicollect.media.cache_control.hours', null);

        $this->assertSame('public, max-age=86400', Common::mediaHourlyCacheControl());
    }

    public function test_media_hourly_cache_control_defaults_to_24_hours_when_invalid(): void
    {
        config()->set('epicollect.media.cache_control.hours', 0);

        $this->assertSame('public, max-age=86400', Common::mediaHourlyCacheControl());
    }

    public function test_media_hourly_cache_control_defaults_to_24_hours_when_not_numeric(): void
    {
        config()->set('epicollect.media.cache_control.hours', 'wrong');

        $this->assertSame('public, max-age=86400', Common::mediaHourlyCacheControl());
    }

    public function test_media_hourly_cache_control_defaults_to_24_hours_when_float_string(): void
    {
        config()->set('epicollect.media.cache_control.hours', '1.9');

        $this->assertSame('public, max-age=86400', Common::mediaHourlyCacheControl());
    }

    public function test_resolve_error_code_returns_label_for_known_code(): void
    {
        $this->assertSame('ec5_67: No forms in this project.', Common::resolveErrorCode('ec5_67'));
    }

    public function test_resolve_error_code_returns_code_unchanged_when_unknown(): void
    {
        $this->assertSame('ec5_99999', Common::resolveErrorCode('ec5_99999'));
    }

    public function test_resolve_error_code_returns_non_ec5_string_unchanged(): void
    {
        $violation = 'The property project is required';
        $this->assertSame($violation, Common::resolveErrorCode($violation));
    }

    public function test_resolve_error_code_returns_malformed_code_unchanged(): void
    {
        $this->assertSame('ec5_abc', Common::resolveErrorCode('ec5_abc'));
    }

    public function test_resolve_error_code_casts_non_string_value_to_string(): void
    {
        $this->assertSame('5', Common::resolveErrorCode(5));
    }
}
