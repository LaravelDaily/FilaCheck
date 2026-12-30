<?php

namespace Filacheck\Rules;

use Composer\InstalledVersions;
use Filacheck\Enums\RuleCategory;
use Filacheck\Rules\Concerns\CalculatesLineNumbers;
use Filacheck\Rules\Concerns\ResolvesFilamentDocsUrl;
use Filacheck\Support\Context;
use Filacheck\Support\Violation;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;

class DeprecatedFilterFormRule implements FixableRule, ProvidesAgentFix
{
    use CalculatesLineNumbers;
    use ResolvesFilamentDocsUrl;

    private const FILTER_CLASSES = [
        'Filter',
        'SelectFilter',
        'MultiSelectFilter',
        'TernaryFilter',
        'TrashedFilter',
        'QueryBuilder',
    ];

    /**
     * @param  ?string  $filamentVersion  Normalized Composer version, defaults to the installed one.
     */
    public function __construct(
        private ?string $filamentVersion = null,
    ) {}

    public function name(): string
    {
        return 'deprecated-filter-form';
    }

    public function category(): RuleCategory
    {
        return RuleCategory::Deprecated;
    }

    public function check(Node $node, Context $context): array
    {
        if (! $this->isFilterSchemaDeprecated()) {
            return [];
        }

        if (! $node instanceof MethodCall) {
            return [];
        }

        if (! $node->name instanceof Identifier) {
            return [];
        }

        if ($node->name->name !== 'schema') {
            return [];
        }

        if (! $this->isFilterContext($node, $context)) {
            return [];
        }

        $nameNode = $node->name;
        $startPos = $nameNode->getStartFilePos();
        $endPos = $nameNode->getEndFilePos() + 1;

        return [
            new Violation(
                level: 'warning',
                message: 'The `schema()` method on filters is deprecated.',
                file: $context->file,
                line: $this->getLineFromPosition($context->code, $startPos),
                suggestion: 'Use `form()` instead of `schema()`. See: ' . $this->filamentDocsUrl('tables/filters/custom'),
                isFixable: true,
                startPos: $startPos,
                endPos: $endPos,
                replacement: 'form',
            ),
        ];
    }

    public function agentFix(Violation $violation): mixed
    {
        return [
            'instructions' => 'Rename the deprecated `schema()` method on filters to `form()`.',
            'next_steps' => [
                'Replace `->schema([...])` with `->form([...])` on the filter. The array of components is unchanged.',
                'Only apply this rename when the chain originates from a filter class (e.g. `Filter`, `SelectFilter`, `TernaryFilter`, `QueryBuilder`) or inside a class that extends one.',
                'Do not rename `schema()` on layout components nested inside the filter form (e.g. `Section`, `Grid`) or on actions — `schema()` is still correct there.',
            ],
            'docs' => $this->filamentDocsUrl('tables/filters/custom'),
        ];
    }

    /**
     * Filament 4.0 deprecated `form()` on filters in favour of `schema()`, then
     * reversed that in 4.16.2 and 5.11.2. Both methods work on every version.
     */
    private function isFilterSchemaDeprecated(): bool
    {
        $version = $this->filamentVersion ?? InstalledVersions::getVersion('filament/tables');

        // Branch installs like `dev-main` have no comparable version, so assume they are current.
        if ($version === null || str_starts_with($version, 'dev-')) {
            return true;
        }

        $reversedIn = version_compare($version, '5.0.0', '>=') ? '5.11.2' : '4.16.2';

        return version_compare($version, $reversedIn, '>=');
    }

    private function isFilterContext(MethodCall $node, Context $context): bool
    {
        $current = $node->var;

        while ($current instanceof MethodCall) {
            $current = $current->var;
        }

        if ($current instanceof StaticCall) {
            if (! $current->class instanceof Name) {
                return false;
            }

            $className = $current->class->toString();
            $shortName = class_basename($className);

            return in_array($shortName, self::FILTER_CLASSES);
        }

        if ($current instanceof Variable && $current->name === 'this') {
            return $this->isInsideFilterClass($context);
        }

        return false;
    }

    private function isInsideFilterClass(Context $context): bool
    {
        if (! preg_match('/class\s+\w+\s+extends\s+(\w+)/', $context->code, $matches)) {
            return false;
        }

        return in_array($matches[1], self::FILTER_CLASSES);
    }
}
