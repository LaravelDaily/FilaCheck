<?php

namespace Filacheck\Rules;

use Filacheck\Enums\RuleCategory;
use Filacheck\Rules\Concerns\CalculatesLineNumbers;
use Filacheck\Rules\Concerns\ResolvesFilamentDocsUrl;
use Filacheck\Support\Context;
use Filacheck\Support\Violation;
use PhpParser\Node;
use PhpParser\Node\Scalar\String_;

class DeprecatedUrlParametersRule implements FixableRule, ProvidesAgentFix
{
    use CalculatesLineNumbers;
    use ResolvesFilamentDocsUrl;

    private const RENAMED_PARAMETERS = [
        'activeRelationManager' => 'relation',
        'activeTab' => 'tab',
        'isTableReordering' => 'reordering',
        'tableFilters' => 'filters',
        'tableGrouping' => 'grouping',
        'tableGroupingDirection' => 'groupingDirection',
        'tableSearch' => 'search',
        'tableSort' => 'sort',
    ];

    public function name(): string
    {
        return 'deprecated-url-parameters';
    }

    public function category(): RuleCategory
    {
        return RuleCategory::Deprecated;
    }

    public function check(Node $node, Context $context): array
    {
        if (! $node instanceof String_) {
            return [];
        }

        $violations = [];
        $stringStart = $node->getStartFilePos();
        $stringEnd = $node->getEndFilePos();
        $rawString = substr($context->code, $stringStart, $stringEnd - $stringStart + 1);

        $isDoc = in_array($node->getAttribute('kind'), [String_::KIND_HEREDOC, String_::KIND_NOWDOC], true);

        if ($isDoc) {
            preg_match('/\A[^\r\n]*(?:\r\n|\n|\r)/', $rawString, $opening);
            $docLabel = $node->getAttribute('docLabel');
            $openingLabelStart = $stringStart + strpos($opening[0], $docLabel);
            $closingLabelStart = $stringEnd + 1 - strlen($docLabel);
            $bodyOffset = strlen($opening[0]);
            $rawString = substr($rawString, $bodyOffset, -strlen($docLabel));
            $stringStart += $bodyOffset;
        } else {
            $bodyOffset = strcspn($rawString, "'\"") + 1;
            $rawString = substr($rawString, $bodyOffset, -1);
            $stringStart += $bodyOffset;
        }

        // Escapes can introduce delimiters that have no matching source byte.
        $nonDelimiters = '/[^?&#=\[\]]+/';
        if (str_contains($rawString, '\\')
            && preg_replace($nonDelimiters, '', $rawString) !== preg_replace($nonDelimiters, '', $node->value)) {
            return [];
        }

        $matches = $this->findParameters($rawString, $isDoc);

        foreach ($matches as [$old, $offset]) {
            $new = self::RENAMED_PARAMETERS[$old];
            $absoluteStart = $stringStart + $offset;
            $absoluteEnd = $absoluteStart + strlen($old);

            $violations[] = new Violation(
                level: 'warning',
                message: "The `{$old}` URL parameter is deprecated.",
                file: $context->file,
                line: $this->getLineFromPosition($context->code, $absoluteStart),
                suggestion: "Use `{$new}` instead of `{$old}`.",
                isFixable: true,
                startPos: $absoluteStart,
                endPos: $absoluteEnd,
                replacement: $new,
            );
        }

        if ($isDoc && $violations !== []) {
            $fixedBody = $rawString;
            foreach (array_reverse($matches) as [$old, $offset]) {
                $fixedBody = substr_replace($fixedBody, self::RENAMED_PARAMETERS[$old], $offset, strlen($old));
            }

            $closingPattern = '/(?:\A|[\r\n])[ \t]*'.preg_quote($docLabel, '/').'(?![A-Za-z0-9_\x80-\xff])/';

            if (preg_match($closingPattern, $fixedBody)) {
                $newLabel = 'FILACHECK_URL_PARAMETERS';
                $suffix = 0;

                while (str_contains($fixedBody, $newLabel)) {
                    $newLabel = 'FILACHECK_URL_PARAMETERS_'.++$suffix;
                }

                foreach ([$openingLabelStart, $closingLabelStart] as $labelStart) {
                    $violations[] = new Violation(
                        level: 'warning',
                        message: 'Preserve the document delimiter after URL-parameter replacements.',
                        file: $context->file,
                        line: $this->getLineFromPosition($context->code, $labelStart),
                        isFixable: true,
                        startPos: $labelStart,
                        endPos: $labelStart + strlen($docLabel),
                        replacement: $newLabel,
                        silent: true,
                    );
                }
            }
        }

        return $violations;
    }

    /** @return list<array{string, int}> */
    private function findParameters(string $body, bool $isDoc): array
    {
        $matches = [];
        $lines = $isDoc ? preg_split('/\r\n|\r|\n/', $body, flags: PREG_SPLIT_OFFSET_CAPTURE) : [[$body, 0]];

        foreach ($lines as [$line, $lineOffset]) {
            if ($isDoc) {
                $indent = strspn($line, " \t");
                $line = substr($line, $indent);
                $lineOffset += $indent;
            }

            $standalone = $isDoc ? rtrim($line, " \t;") : $line;
            if (isset(self::RENAMED_PARAMETERS[$standalone])) {
                $matches[] = [$standalone, $lineOffset];

                continue;
            }

            $query = substr($line, 0, strcspn($line, '#'));
            $queryMarker = strpos($query, '?');
            if (! str_starts_with($query, '&') && $queryMarker !== false) {
                $query = substr($query, $queryMarker + 1);
                $lineOffset += $queryMarker + 1;
            } elseif (! preg_match('/\A(?:&|[A-Za-z0-9_.%~\[\]-]+=)/', $query)) {
                continue;
            }

            preg_match_all('/(?:\A|&)\K[A-Za-z0-9_]+(?==|&|\[|%5[bB]|\z)/', $query, $keys, PREG_OFFSET_CAPTURE);
            foreach ($keys[0] as [$key, $keyOffset]) {
                if (isset(self::RENAMED_PARAMETERS[$key])) {
                    $matches[] = [$key, $lineOffset + $keyOffset];
                }
            }
        }

        return $matches;
    }

    public function agentFix(Violation $violation): mixed
    {
        return [
            'instructions' => 'Rename the deprecated Livewire URL query-string parameter to its v4 equivalent.',
            'next_steps' => [
                'Rename the parameter inside the string literal: `activeRelationManager`→`relation`, `activeTab`→`tab`, `isTableReordering`→`reordering`, `tableFilters`→`filters`, `tableGrouping`→`grouping`, `tableGroupingDirection`→`groupingDirection`, `tableSearch`→`search`, `tableSort`→`sort`.',
                'These parameter names also appear in the `#[Url]` attribute and `$queryString` arrays on Livewire components — keep the surrounding code intact, just swap the key.',
                'Each occurrence is reported as its own violation so apply the fix to every match in the file.',
            ],
            'docs' => $this->filamentDocsUrl('resources/overview'),
        ];
    }
}
