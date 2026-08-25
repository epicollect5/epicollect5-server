<?php

namespace ec5\Services\Project;

use ec5\DTO\ProjectDefinitionDTO;
use ec5\DTO\ProjectDTO;
use ec5\DTO\ProjectExtraDTO;
use ec5\DTO\ProjectMappingDTO;
use ec5\DTO\ProjectStatsDTO;
use ec5\Http\Validation\Project\Mapping\RuleImportProjectMapping as ImportProjectMappingValidator;
use ec5\Http\Validation\Project\RuleImportJson as ImportJsonValidator;
use ec5\Http\Validation\Project\RuleProjectDefinition as ProjectDefinitionValidator;
use ec5\Http\Validation\Schemas\ProjectSchemaValidator;
use ec5\Models\Project\Project;
use ec5\Services\Mapping\ProjectMappingService;
use ec5\Libraries\Utilities\Common;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ProjectValidationService
{
    private const string DISK = 'temp';
    private const string DIR = 'validate-projects';

    public function __construct(
        private ImportJsonValidator $importJsonValidator,
        private ProjectSchemaValidator $projectSchemaValidator,
        private ProjectDefinitionValidator $projectDefinitionValidator,
        private ImportProjectMappingValidator $importProjectMappingValidator
    ) {
    }

    /**
     * Validate a single project's default mapping and definition using the same
     * chain as POST api/import/project/validate. On failure, append a row to the
     * per-admin failures CSV.
     *
     * @return array{slug:string, name:string, ref:string, status:string, schema_id:string, errors:array}
     */
    public function validateProject(string $slug): array
    {
        $projectRow = Project::where('slug', $slug)
            ->where('status', '<>', 'archived')
            ->first();

        if (!$projectRow) {
            return [
                'slug' => $slug,
                'name' => '',
                'ref' => '',
                'status' => 'fail',
                'schema_id' => '',
                'errors' => ['project not found']
            ];
        }

        // Source DTO — initialised from the database, used ONLY to extract the project's
        // definition and default mapping so we can build the validation payload. It is never
        // passed to the validators, because validating against a DTO pre-loaded with the
        // project's real mappings causes spurious collisions (e.g. ec5_228 "mapping name
        // already exists" when a custom default mapping name like "Test" matches itself).
        $sourceDTO = new ProjectDTO(
            new ProjectDefinitionDTO(),
            new ProjectExtraDTO(),
            new ProjectMappingDTO(),
            new ProjectStatsDTO(),
            new ProjectMappingService()
        );
        $sourceDTO->initAllDTOs(Project::findBySlug($slug));

        // A project with no definition (e.g. missing project_structures row) cannot be validated.
        if (empty($sourceDTO->getProjectDefinition()->getData()['project'] ?? [])) {
            return $this->fail(
                $sourceDTO,
                $projectRow,
                ['project_definition' => ['ec5_67']]
            );
        }

        $definition = $sourceDTO->getSanitisedProjectDefinition();

        // Skip projects that have no questions yet — a project whose forms all have
        // zero inputs is not "broken", it just has nothing to validate. Reporting these
        // as failures would flood the CSV with schema "at least 1 item" noise.
        if ($this->hasNoQuestions($definition)) {
            return [
                'slug' => $sourceDTO->slug,
                'name' => $sourceDTO->name,
                'ref' => $sourceDTO->ref,
                'status' => 'skipped',
                'schema_id' => $this->projectSchemaValidator->schemaId(),
                'errors' => ['no_questions' => ['ec5_68']]
            ];
        }

        // Default mapping only — mimics project imports/exports.
        $mappingDTO = $sourceDTO->getProjectMapping();
        $defaultIndex = $mappingDTO->getDefaultMapIndex();
        $mapping = $mappingDTO->getData()[$defaultIndex] ?? null;

        $payload = [
            'data' => $definition,
            'meta' => [
                'project_mapping' => $mapping !== null ? [$mapping] : []
            ]
        ];

        // Validate the payload using the shared core — identical to the
        // POST api/import/project/validate endpoint's 3-stage chain.
        $result = $this->runValidationStages($payload);
        if ($result['status'] === 'fail') {
            return $this->fail($sourceDTO, $projectRow, $result['errors']);
        }

        return [
            'slug' => $sourceDTO->slug,
            'name' => $sourceDTO->name,
            'ref' => $sourceDTO->ref,
            'status' => 'pass',
            'schema_id' => $this->projectSchemaValidator->schemaId(),
            'errors' => []
        ];
    }

    /**
     * Validate a raw import payload (the same shape POST api/import/project/validate
     * receives) through the 3-stage chain. Returns the outcome plus raw, unformatted
     * errors so callers can shape them for their own transport (HTTP envelope vs CSV).
     *
     * @return array{status:string, name:string, ref:string, schema_id:string, stage:string, errors:array}
     */
    public function validateImportPayload(array $data): array
    {
        $result = $this->runValidationStages($data);

        if ($result['status'] === 'pass') {
            return [
                'status' => 'pass',
                'name' => $result['name'],
                'ref' => $result['ref'],
                'schema_id' => $result['schema_id'],
                'errors' => [],
                'warning' => null,
            ];
        }

        $errors = $result['stage'] === 'schema'
            ? $this->formatSchemaViolations($result['errors'], $result['schema_id'])
            : $this->formatKeyedErrors($result['errors']);

        return [
            'status' => 'fail',
            'name' => $result['name'],
            'ref' => $result['ref'],
            'schema_id' => $result['schema_id'],
            'errors' => $errors,
            'warning' => $this->computeLegacyAutoFixWarning($data),
        ];
    }

    /**
     * Run the 3-stage import validation chain: basic structure, JSON Schema, then
     * definition + mapping. Returns a normalised result with the raw errors of the
     * failing stage (or an empty array on pass).
     *
     * @return array{status:string, name:string, ref:string, schema_id:string, stage:string, errors:array}
     */
    private function runValidationStages(array $data): array
    {
        $name = data_get($data, 'data.project.name', 'Imported Project');
        $ref = data_get($data, 'data.project.ref', '');

        // 1. Basic structure check — data required, data.type = 'project', data.project is array.
        $this->importJsonValidator->validate($data);
        if ($this->importJsonValidator->hasErrors()) {
            return $this->stageResult('fail', $name, $ref, 'json', $this->importJsonValidator->errors());
        }

        // 2. JSON Schema validation — full structural gate against the project schema.
        if (!$this->projectSchemaValidator->validate($data)) {
            return $this->stageResult('fail', $name, $ref, 'schema', $this->projectSchemaValidator->violations());
        }

        // 3. Definition + mapping validation. Use a FRESH, empty DTO — exactly like the one
        // injected into the validateImport endpoint. This ensures the mapping validator's
        // additionalChecks only sees the EC5 AUTO mapping it builds internally, never the
        // project's real mappings, so a custom default mapping name does not collide with itself.
        $validateDTO = new ProjectDTO(
            new ProjectDefinitionDTO(),
            new ProjectExtraDTO(),
            new ProjectMappingDTO(),
            new ProjectStatsDTO(),
            new ProjectMappingService()
        );

        try {
            $validateDTO->validateProjectDefinitionAndMappings(
                $data['data'],
                $this->projectDefinitionValidator,
                data_get($data, 'meta.project_mapping'),
                $this->importProjectMappingValidator
            );
        } catch (Throwable $e) {
            $errors = $this->importProjectMappingValidator->errors();
            if (empty($errors)) {
                $errors = $this->projectDefinitionValidator->errors();
            }
            if (empty($errors)) {
                $errors = ['validation' => ['ec5_39']];
            }
            return $this->stageResult('fail', $name, $ref, 'definition', $errors);
        }

        return $this->stageResult('pass', $name, $ref, 'definition', []);
    }

    /**
     * @return array{status:string, name:string, ref:string, schema_id:string, stage:string, errors:array}
     */
    private function stageResult(string $status, string $name, string $ref, string $stage, array $errors): array
    {
        return [
            'status' => $status,
            'name' => $name,
            'ref' => $ref,
            'schema_id' => $this->projectSchemaValidator->schemaId(),
            'stage' => $stage,
            'errors' => $errors,
        ];
    }

    /**
     * If the raw payload fails validation solely because of legacy issues that are
     * automatically fixed during import (see ProjectDefinitionSanitiserService::sanitiseProjectDefinitionForExport),
     * return a warning so clients know the payload would import successfully.
     * Returns null when the failure is not fully auto-fixable.
     */
    private function computeLegacyAutoFixWarning(array $data): ?string
    {
        // Auto-fixable issues only ever live inside data.project; if the basic
        // structure is missing, this is a genuine error with nothing to fix.
        $project = data_get($data, 'data.project');
        if (!is_array($project)) {
            return null;
        }

        // Build a sanitised copy of the definition — mirrors what the import path applies.
        $sanitised = $data;
        if (isset($sanitised['data'])) {
            $sanitised['data'] = ProjectDefinitionSanitiserService::sanitiseProjectDefinitionForExport($sanitised['data']);
        }

        // Schema gate on the sanitised copy.
        if (!$this->projectSchemaValidator->validate($sanitised)) {
            return null;
        }

        // Definition + mapping gate on the sanitised copy, using a fresh DTO so we do not
        // mutate the validated one.
        $sanitisedDTO = new ProjectDTO(
            new ProjectDefinitionDTO(),
            new ProjectExtraDTO(),
            new ProjectMappingDTO(),
            new ProjectStatsDTO(),
            new ProjectMappingService()
        );

        try {
            $sanitisedDTO->validateProjectDefinitionAndMappings(
                $sanitised['data'],
                $this->projectDefinitionValidator,
                data_get($sanitised, 'meta.project_mapping'),
                $this->importProjectMappingValidator
            );
        } catch (Throwable) {
            return null;
        }

        // If the sanitised copy passes, every raw failure was auto-fixable.
        return config('epicollect.codes.ec5_409');
    }

    /**
     * Format raw JSON Schema violations into the flat error objects used by the API response.
     */
    private function formatSchemaViolations(array $violations, string $schemaId): array
    {
        return array_map(function (string $message) use ($schemaId): array {
            return [
                'schema' => $schemaId,
                'title' => $message,
                'source' => 'project-json-validator',
            ];
        }, $violations);
    }

    /**
     * Parse a keyed error structure (['source' => ['ec5_xxx', ...]]) into the
     * flat error objects used by the response, mirroring Response::apiErrorCode.
     */
    private function formatKeyedErrors(array $errors): array
    {
        $parsed = [];
        foreach ($errors as $key => $error) {
            if (!is_array($error)) {
                continue;
            }
            foreach ($error as $errorValue) {
                if ($key === 'question') {
                    $parsed[] = [
                        'code' => 'question',
                        'title' => $errorValue,
                        'source' => 'question',
                    ];
                } else {
                    $parsed[] = [
                        'code' => $errorValue,
                        'title' => str_contains($errorValue, 'ec5_')
                            ? config('epicollect.codes.' . $errorValue)
                            : $errorValue,
                        'source' => $key,
                    ];
                }
            }
        }
        return $parsed;
    }

    /**
     * @param array $errors
     * @return array{slug:string, name:string, ref:string, status:string, schema_id:string, errors:array}
     */
    private function fail(ProjectDTO $projectDTO, object $projectRow, array $errors): array
    {
        $result = [
            'slug' => $projectDTO->slug,
            'name' => $projectDTO->name,
            'ref' => $projectDTO->ref,
            'url' => rtrim(config('app.url'), '/') . '/project/' . $projectDTO->slug,
            'status' => 'fail',
            'schema_id' => $this->projectSchemaValidator->schemaId(),
            'errors' => $errors
        ];

        $this->appendFailure($result);

        return $result;
    }

    /**
     * Append a failed project row to the failures CSV.
     */
    private function appendFailure(array $row): void
    {
        $csvPath = self::DIR . '/failures.csv';
        $storage = Storage::disk(self::DISK);

        if (!$storage->exists(self::DIR)) {
            $storage->makeDirectory(self::DIR);
        }

        $exists = $storage->exists($csvPath);

        $handle = fopen($storage->path($csvPath), 'a');
        if ($handle === false) {
            return;
        }

        if (!$exists) {
            fputcsv($handle, ['slug', 'name', 'project_ref', 'url', 'errors']);
        }

        $errors = $row['errors'] ?? [];
        $flat = [];
        array_walk_recursive($errors, function ($value) use (&$flat): void {
            $flat[] = Common::resolveErrorCode($value);
        });

        fputcsv($handle, [
            $row['slug'] ?? '',
            $row['name'] ?? '',
            $row['ref'] ?? '',
            $row['url'] ?? '',
            implode(' | ', $flat)
        ]);
        fclose($handle);
    }

    /**
     * Path (relative to disk) of the failures CSV, if it exists.
     */
    public function failuresCsvPath(): ?string
    {
        $csvPath = self::DIR . '/failures.csv';
        if (!Storage::disk(self::DISK)->exists($csvPath)) {
            return null;
        }

        return $csvPath;
    }

    /**
     * Remove any existing failures CSV so a fresh run starts clean.
     */
    public function resetFailures(): void
    {
        $csvPath = self::DIR . '/failures.csv';
        if (Storage::disk(self::DISK)->exists($csvPath)) {
            Storage::disk(self::DISK)->delete($csvPath);
        }
    }

    /**
     * A project "has no questions" when every form has an empty inputs array.
     */
    private function hasNoQuestions(array $definition): bool
    {
        $forms = $definition['project']['forms'] ?? [];
        if (empty($forms)) {
            return true;
        }

        foreach ($forms as $form) {
            $inputs = $form['inputs'] ?? [];
            if (!empty($inputs)) {
                return false;
            }
        }

        return true;
    }

}
