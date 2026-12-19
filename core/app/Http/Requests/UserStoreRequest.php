<?php

namespace App\Http\Requests;

use App\Exceptions\ProblemException;
use App\Http\Requests\Concerns\BuildsNewProjectInput;
use App\Http\Requests\Concerns\RefusesBodyThatIsNoObject;
use App\Http\Requests\Concerns\ReportsProblems;
use App\Lib\Host\HostMemory;
use App\Lib\Host\HostMemoryProbe;
use App\Lib\Project\Create\CreateShape;
use App\Lib\Project\NewProjectRules;
use App\Mcp\Tools\Api\ApiTool;
use Illuminate\Foundation\Http\FormRequest;

class UserStoreRequest extends FormRequest
{
    use BuildsNewProjectInput;
    use RefusesBodyThatIsNoObject;
    use ReportsProblems;

    /** What the caller called the project name: problems are reported under it. */
    private string $nameField = 'username';

    private ?HostMemory $hostMemory = null;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->refuseMissingBody();
        $this->refuseBodyThatIsNoObject();
        $this->refuseUnknownFields();

        // `name` is accepted for `username`; see NewProjectRules::normalised().
        [$changes, $this->nameField] = NewProjectRules::normalised($this->all(), $this->hostMemory());
        if ($changes !== []) {
            $this->merge($changes);
        }
    }

    /** The flat body takes no key it does not have, as the typed body already says. */
    private function refuseUnknownFields(): void
    {
        $unknown = array_values(array_diff(array_keys($this->all()), NewProjectRules::flatKeys()));
        if ($unknown === []) {
            return;
        }

        throw ProblemException::of(array_map(
            static fn (string $key): array => [
                'field' => $key,
                'code' => 'unknown_field',
                'message' => "`{$key}` is not a field of this body.",
            ],
            $unknown
        ));
    }

    /**
     * A recipe or stages the create would never build with are refused as the typed body refuses them; a malformed one
     * is reported as malformed first.
     */
    protected function passedValidation(): void
    {
        $sent = [
            RecipeChoiceInput::FIELD => RecipeChoiceInput::parse($this->input(RecipeChoiceInput::FIELD)),
            DeployPlanInput::FIELD => DeployPlanInput::parse($this->input(DeployPlanInput::FIELD)),
        ];
        $runtime = $this->createsContainer() ? CreateShape::RUNTIME_CONTAINER : CreateShape::RUNTIME_PHP_HOSTING;
        $gitRepo = $this->input('git_repo');
        $source = is_string($gitRepo) && trim($gitRepo) !== '' ? CreateShape::SOURCE_GIT : CreateShape::SOURCE_NONE;

        $problems = [];
        foreach ($sent as $field => $value) {
            $refused = $value !== null ? CreateShape::buildRefusal($runtime, $source, $field) : null;
            if ($refused !== null) {
                $problems[] = ['field' => $field, 'code' => 'field_not_allowed', 'message' => $refused];
            }
        }
        if ($problems !== []) {
            throw ProblemException::of($problems);
        }
    }

    public function rules(): array
    {
        return NewProjectRules::rules($this->nameField, $this->input('domain'), NewProjectRules::createsContainer($this->all()), tunnel: $this->input('tunnel'), memory: $this->hostMemory());
    }

    /** One reading for the default memory limit and its check: MemTotal can move between two. */
    protected function hostMemory(): HostMemory
    {
        return $this->hostMemory ??= HostMemoryProbe::current();
    }

    /** A container project: template dind or a git_repo; anything else is classic hosting. */
    public function createsContainer(): bool
    {
        return NewProjectRules::createsContainer($this->all());
    }

    /** `name` or `username`, whichever the caller sent. */
    public function nameField(): string
    {
        return $this->nameField;
    }

    public function attributes(): array
    {
        return ['username' => $this->nameField];
    }

    protected function reportedField(string $field): string
    {
        return $field === 'username' ? $this->nameField : $field;
    }

    protected function expectations(): array
    {
        return NewProjectRules::expectations();
    }

    /**
     * POST /projects and POST /users document their body as required: a call that sent none at all made and deployed a
     * project with every field generated. `{}` is still the documented empty container project. An MCP tool call
     * builds its body from its arguments, so one without any is that same `{}`.
     *
     * @throws ProblemException 400 `body_required`
     */
    protected function refuseMissingBody(): void
    {
        if ($this->attributes->get(ApiTool::VIA_ATTRIBUTE) === true
            || trim((string) $this->getContent()) !== '' || $this->request->all() !== []) {
            return;
        }
        $e = ProblemException::one('body', 'body_required', 'Send the project as a JSON body. {} makes an empty container project with a generated name and domain.');
        $e->status = 400;

        throw $e;
    }
}
