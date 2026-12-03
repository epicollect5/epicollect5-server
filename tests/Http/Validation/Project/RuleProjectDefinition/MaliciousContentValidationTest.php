<?php

/** @noinspection ALL */

namespace Tests\Http\Validation\Project\RuleProjectDefinition;

use ec5\DTO\ProjectDTO;
use ec5\Http\Validation\Project\RuleProjectDefinitionDetails;
use ec5\Libraries\Generators\ProjectDefinitionGenerator;
use ec5\Services\Mapping\ProjectMappingService;
use Exception;

class MaliciousContentValidationTest extends RuleProjectDefinitionBaseTest
{
    /**
     * Payloads containing < or > are rejected by ec5_no_html in many contexts,
     * but some payloads (links, base64/data URIs, javascript: without angle brackets)
     * have no HTML/tag validation in question/possible-answer fields.
     *
     * This harness documents what currently passes project definition validation.
     */
    public function test_malicious_content_in_questions_and_possible_answers_passes_validation(): void
    {
        $project = $this->createProjectFromGeneratedDefinition();

        $payloadsWithoutAngleBrackets = [
            'https://evil.example/phish?token=abc',
            'javascript:alert(1)',
            'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAAB',
            'data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==',
            'onerror=alert(1)',
            '[click me](javascript:alert(1))',
        ];

        $projectDefinition = $project->getProjectDefinition()->getData();
        $form = &$projectDefinition['project']['forms'][0];

        // Inject into text/textarea/phone/barcode question labels.
        $textLikeTypes = ['text', 'textarea', 'phone', 'barcode'];
        $payloadIndex = 0;
        foreach ($form['inputs'] as &$input) {
            if (in_array($input['type'], $textLikeTypes, true)) {
                $payload = $payloadsWithoutAngleBrackets[$payloadIndex % count($payloadsWithoutAngleBrackets)];
                $input['question'] = substr($payload, 0, 255);
                $payloadIndex++;
            }

            // Inject into possible answer labels for choice/search inputs.
            if (!empty($input['possible_answers']) && is_array($input['possible_answers'])) {
                foreach ($input['possible_answers'] as $paIndex => &$possibleAnswer) {
                    $payload = $payloadsWithoutAngleBrackets[$paIndex % count($payloadsWithoutAngleBrackets)];
                    $possibleAnswer['answer'] = substr($payload, 0, 250);
                }
                unset($possibleAnswer);
            }

            // Also cover group and branch child inputs.
            $this->injectPayloadsIntoChildInputs($input, $payloadsWithoutAngleBrackets);
        }
        unset($input);

        $project->addProjectDefinition($projectDefinition);

        $this->ruleProjectDefinition->validate($project);
        $this->assertFalse(
            $this->ruleProjectDefinition->hasErrors(),
            'Expected malicious-looking question/possible answer content without < > to pass validation. Errors: '
            . json_encode($this->ruleProjectDefinition->errors())
        );
    }

    public function test_html_tag_payloads_in_questions_and_possible_answers_pass_validation(): void
    {
        $project = $this->createProjectFromGeneratedDefinition();

        // ec5_no_html is not applied to question/possible answer text by RuleInput.
        $htmlPayloads = [
            '<script>alert(1)</script>',
            '<img src=x onerror=alert(1)>',
            '<a href="javascript:alert(1)">click</a>',
            '<img src="data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAAB">',
        ];

        $projectDefinition = $project->getProjectDefinition()->getData();
        $form = &$projectDefinition['project']['forms'][0];

        $textLikeTypes = ['text', 'textarea', 'phone', 'barcode'];
        $payloadIndex = 0;
        foreach ($form['inputs'] as &$input) {
            if (in_array($input['type'], $textLikeTypes, true)) {
                $input['question'] = substr($htmlPayloads[$payloadIndex % count($htmlPayloads)], 0, 255);
                $payloadIndex++;
            }

            if (!empty($input['possible_answers']) && is_array($input['possible_answers'])) {
                foreach ($input['possible_answers'] as $paIndex => &$possibleAnswer) {
                    $possibleAnswer['answer'] = substr($htmlPayloads[$paIndex % count($htmlPayloads)], 0, 250);
                }
                unset($possibleAnswer);
            }

            $this->injectPayloadsIntoChildInputs($input, $htmlPayloads);
        }
        unset($input);

        $project->addProjectDefinition($projectDefinition);

        $this->ruleProjectDefinition->validate($project);
        $this->assertFalse(
            $this->ruleProjectDefinition->hasErrors(),
            'Expected HTML-tag question/possible answer content to pass current project definition validation. Errors: '
            . json_encode($this->ruleProjectDefinition->errors())
        );
    }

    public function test_html_tag_payloads_in_readme_question_pass_validation(): void
    {
        $project = $this->createProjectFromGeneratedDefinition();
        $projectDefinition = $project->getProjectDefinition()->getData();
        $formRef = $projectDefinition['project']['forms'][0]['ref'];

        $projectDefinition['project']['forms'][0]['inputs'][] = [
            'max' => null,
            'min' => null,
            'ref' => $formRef . '_' . uniqid(),
            'type' => 'readme',
            'group' => [],
            'jumps' => [],
            'regex' => null,
            'branch' => [],
            'verify' => false,
            'default' => '',
            'is_title' => false,
            'question' => '<p>Safe</p><script>alert(1)</script><img src=x onerror=alert(1)><a href="javascript:alert(1)">x</a>',
            'uniqueness' => 'none',
            'is_required' => false,
            'datetime_format' => null,
            'possible_answers' => [],
            'set_to_current_datetime' => false
        ];

        $project->addProjectDefinition($projectDefinition);
        $this->ruleProjectDefinition->validate($project);

        $this->assertFalse(
            $this->ruleProjectDefinition->hasErrors(),
            'Expected README question HTML content to pass current project definition validation. Errors: '
            . json_encode($this->ruleProjectDefinition->errors())
        );
    }

    public function test_html_tag_payloads_in_project_description_are_rejected_by_ec5_no_html(): void
    {
        $validator = new RuleProjectDefinitionDetails();
        $project = $this->createProjectFromGeneratedDefinition();
        $projectDetails = $project->getProjectDefinition()->getData()['project'];

        $projectDetails['description'] = '<script>alert(1)</script>';
        $validator->validate($projectDetails);

        $this->assertTrue($validator->hasErrors());
        $this->assertArrayHasKey('description', $validator->errors());
    }

    /**
     * @throws Exception
     */
    private function createProjectFromGeneratedDefinition(): ProjectDTO
    {
        $project = new ProjectDTO(
            $this->projectDefinition,
            $this->projectExtra,
            $this->projectMapping,
            $this->projectStats,
            new ProjectMappingService()
        );

        $generated = ProjectDefinitionGenerator::createProject(1);
        $projectMock = $generated['data']['project'];
        $projectMock['form_name'] = $projectMock['forms'][0]['name'];

        $project->create($projectMock['ref'], $projectMock);
        unset($projectMock['form_name']);

        $project->addProjectDefinition([
            'id' => $projectMock['ref'],
            'project' => $projectMock
        ]);

        return $project;
    }

    private function injectPayloadsIntoChildInputs(array &$input, array $payloads): void
    {
        foreach (['group', 'branch'] as $collectionKey) {
            if (empty($input[$collectionKey]) || !is_array($input[$collectionKey])) {
                continue;
            }

            foreach ($input[$collectionKey] as $childIndex => &$childInput) {
                $payload = $payloads[$childIndex % count($payloads)];
                if (in_array($childInput['type'], ['text', 'textarea', 'phone', 'barcode', 'readme'], true)) {
                    $childInput['question'] = substr($payload, 0, $childInput['type'] === 'readme' ? 1000 : 255);
                }

                if (!empty($childInput['possible_answers']) && is_array($childInput['possible_answers'])) {
                    foreach ($childInput['possible_answers'] as $paIndex => &$possibleAnswer) {
                        $possibleAnswer['answer'] = substr($payloads[$paIndex % count($payloads)], 0, 250);
                    }
                    unset($possibleAnswer);
                }

                $this->injectPayloadsIntoChildInputs($childInput, $payloads);
            }
            unset($childInput);
        }
    }
}
