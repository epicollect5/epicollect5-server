<?php

namespace ec5\Services\Project;

use ec5\Libraries\Utilities\Strings;

class ProjectDefinitionSanitiserService
{
    public static function sanitiseProjectDefinitionForExport(array $projectDefinition): array
    {
        //[BUG] trim new lines form descriptions as these can cause issues with export and import
        $projectDefinition['project']['small_description'] = trim($projectDefinition['project']['small_description']);
        $projectDefinition['project']['description'] = trim($projectDefinition['project']['description']);
        unset($projectDefinition['project']['logo_url']);

        // [BUG] where small description is too short on old projects, add '_' to make it valid
        $smallDescriptionMinLength = config('epicollect.limits.project.small_desc.min');
        // Use multibyte-safe length check and padding to support UTF-8 languages
        $smallDesc = $projectDefinition['project']['small_description'];
        if (mb_strlen($smallDesc, 'UTF-8') < $smallDescriptionMinLength) {
            $needed = $smallDescriptionMinLength - mb_strlen($smallDesc, 'UTF-8');
            // Pad with ASCII underscores (single-byte) to reach the required character count
            $projectDefinition['project']['small_description'] = $smallDesc . str_repeat('_', $needed);
        }

        //[BUG] where small description has invalid characters, replace with '_'
        $projectDefinition['project']['small_description'] = str_replace(
            ['<', '>'],
            '_',
            $projectDefinition['project']['small_description']
        );

        // [BUG] where some descriptions have invisible/whitespace characters, these must be replaced with a normal space
        $projectDefinition['project']['small_description'] = Strings::collapseWhitespace(
            $projectDefinition['project']['small_description']
        );
        $projectDefinition['project']['description'] = Strings::collapseWhitespace(
            $projectDefinition['project']['description']
        );
        // [BUG] where the description is whitespace-only (e.g. "\r\n" introduced by a
        // legacy / Windows-CRLF import), collapseWhitespace leaves a single space which
        // fails the JSON Schema (anyOf: empty OR 3-3000 chars). Normalise it to the
        // schema-legal empty string instead.
        if (trim($projectDefinition['project']['description']) === '') {
            $projectDefinition['project']['description'] = '';
        }

        if (!isset($projectDefinition['project']['forms']) || !is_array($projectDefinition['project']['forms'])) {
            return $projectDefinition;
        }

        foreach ($projectDefinition['project']['forms'] as $formIndex => $form) {
            // [BUG] sanitise form name to remove any invisible/whitespace characters
            if (isset($form['name'])) {
                $projectDefinition['project']['forms'][$formIndex]['name'] = Strings::collapseWhitespace($form['name']);
            }

            if (!isset($form['inputs']) || !is_array($form['inputs'])) {
                continue;
            }

            self::sanitizeJumpsInInputList($projectDefinition['project']['forms'][$formIndex]['inputs']);

            foreach ($form['inputs'] as $inputIndex => $input) {
                // [BUG] where group has inputs when the question is branch, it should be an empty array
                if (
                    isset($input['type']) &&
                    $input['type'] === config('epicollect.strings.inputs_type.branch')
                ) {
                    $projectDefinition['project']['forms'][$formIndex]['inputs'][$inputIndex]['group'] = [];
                }

                // [BUG] sanitise min and max for decimal inputs to ensure leading zero
                self::sanitizeDecimalInInput($projectDefinition['project']['forms'][$formIndex]['inputs'][$inputIndex]);
            }
        }

        return $projectDefinition;
    }

    /**
     * Recursively sanitize jumps in an input and its nested branch and group inputs.
     */
    public static function sanitizeProjectDefinitionForUse(array|string $projectDefinitionData): array|string
    {
        if (!is_array($projectDefinitionData)) {
            $projectDefinitionData = json_decode($projectDefinitionData, true);
        }

        if (
            !is_array($projectDefinitionData) ||
            !isset($projectDefinitionData['project']['forms']) ||
            !is_array($projectDefinitionData['project']['forms'])
        ) {
            return $projectDefinitionData;
        }

        foreach ($projectDefinitionData['project']['forms'] as $formIndex => $form) {
            if (!isset($form['inputs']) || !is_array($form['inputs'])) {
                continue;
            }

            self::sanitizeJumpsInInputList($projectDefinitionData['project']['forms'][$formIndex]['inputs']);
        }

        return $projectDefinitionData;
    }

    private static function sanitizeJumpsInInputList(array &$inputs, bool $stripTerminalEndJumps = true): void
    {
        $lastInputIndex = count($inputs) - 1;

        foreach ($inputs as $inputIndex => &$input) {
            self::sanitizeJumpsInInput($input, $stripTerminalEndJumps && $inputIndex === $lastInputIndex);
        }
    }

    /**
     * Recursively sanitize jumps in an input and its nested branch and group inputs.
     */
    private static function sanitizeJumpsInInput(array &$input, bool $removeEndJumpToTerminalInput = false): void
    {
        // Sanitize jumps at this input level
        if (isset($input['jumps']) && is_array($input['jumps'])) {
            foreach ($input['jumps'] as $jumpIndex => $jump) {
                // Remove 'has_valid_destination' if present
                if (isset($jump['has_valid_destination'])) {
                    unset($input['jumps'][$jumpIndex]['has_valid_destination']);
                }

                if ($removeEndJumpToTerminalInput && isset($jump['to']) && $jump['to'] === 'END') {
                    unset($input['jumps'][$jumpIndex]);
                    continue;
                }

                // Set answer_ref to null if needed
                if (
                    isset($jump['to'], $jump['when']) &&
                    $jump['to'] === 'END' &&
                    $jump['when'] === 'ALL' &&
                    (!isset($jump['answer_ref']) || $jump['answer_ref'] === '')
                ) {
                    $input['jumps'][$jumpIndex]['answer_ref'] = null;
                }
            }

            $input['jumps'] = array_values($input['jumps']);
        }

        // Recursively sanitize branch inputs
        if (isset($input['branch']) && is_array($input['branch'])) {
            self::sanitizeJumpsInInputList($input['branch']);
        }

        // Recursively sanitize group inputs
        if (isset($input['group']) && is_array($input['group'])) {
            self::sanitizeJumpsInInputList($input['group'], false);
        }
    }

    /**
     * Sanitize decimal value to ensure it has a leading zero if missing.
     * E.g., .5 becomes 0.5, -.78 becomes -0.78
     */
    private static function sanitizeDecimalValue(mixed $value): mixed
    {
        if (is_string($value) && preg_match('/^(-?)\.(\d+)$/', $value, $matches)) {
            return $matches[1] . '0.' . $matches[2];
        }
        return $value;
    }

    /**
     * Recursively sanitize decimal min and max in an input and its nested branch and group inputs.
     */
    private static function sanitizeDecimalInInput(array &$input): void
    {
        if (isset($input['type']) && $input['type'] === config('epicollect.strings.inputs_type.decimal')) {
            if (isset($input['min'])) {
                $input['min'] = self::sanitizeDecimalValue($input['min']);
            }
            if (isset($input['max'])) {
                $input['max'] = self::sanitizeDecimalValue($input['max']);
            }
        }

        // Sanitize branch inputs
        if (isset($input['branch']) && is_array($input['branch'])) {
            foreach ($input['branch'] as &$branchInput) {
                self::sanitizeDecimalInInput($branchInput);
            }
        }

        // Sanitize group inputs
        if (isset($input['group']) && is_array($input['group'])) {
            foreach ($input['group'] as &$groupInput) {
                self::sanitizeDecimalInInput($groupInput);
            }
        }
    }
}
