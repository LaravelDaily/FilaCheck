<?php

use Filacheck\Rules\DeprecatedUrlParametersRule;

it('renames doc delimiters when body replacements create a closing label', function (string $quote, string $newline, string $indent, string $punctuation) {
    $code = '<?php'.$newline.'$value = <<<'.$quote.'search'.$quote.$newline
        .$indent.'?tableSearch=one'.$newline.$indent.'tableSearch'.$punctuation.$newline
        .$indent.'unchanged'.$newline.$indent.'search;';
    $expected = '<?php'.$newline.'$value = <<<'.$quote.'FILACHECK_URL_PARAMETERS'.$quote.$newline
        .$indent.'?search=one'.$newline.$indent.'search'.$punctuation.$newline
        .$indent.'unchanged'.$newline.$indent.'FILACHECK_URL_PARAMETERS;';

    $this->assertCodeResolves($code);
    $violations = $this->scanCode(new DeprecatedUrlParametersRule, $code);
    $visible = array_values(array_filter($violations, fn ($violation) => ! $violation->silent));
    $silent = array_values(array_filter($violations, fn ($violation) => $violation->silent));

    expect($visible)->toHaveCount(2);
    expect($silent)->toHaveCount(2);
    expect($visible[0]->startPos)->toBe(strpos($code, '?tableSearch') + 1);
    expect($visible[1]->startPos)->toBe(strpos($code, $newline.$indent.'tableSearch') + strlen($newline.$indent));
    expect($silent[0]->startPos)->toBe(strpos($code, 'search'));
    expect($silent[1]->startPos)->toBe(strrpos($code, 'search'));

    usort($violations, fn ($a, $b) => $a->startPos <=> $b->startPos);
    $previousEnd = 0;

    foreach ($violations as $violation) {
        $old = $violation->silent ? 'search' : 'tableSearch';
        expect($violation->startPos)->toBeGreaterThanOrEqual($previousEnd);
        expect($violation->endPos)->toBe($violation->startPos + strlen($old));
        expect(substr($code, $violation->startPos, strlen($old)))->toBe($old);
        expect($violation->replacement)->toBe($violation->silent ? 'FILACHECK_URL_PARAMETERS' : 'search');
        $previousEnd = $violation->endPos;
    }

    $fixedCode = $this->scanAndFix(new DeprecatedUrlParametersRule, $code);

    expect($fixedCode)->toBe($expected);
    $this->assertCodeResolves($fixedCode);
    expect($this->scanCode(new DeprecatedUrlParametersRule, $fixedCode))->toBe([]);
})->with(['heredoc' => [''], 'nowdoc' => ["'"]])
    ->with(['LF' => ["\n"], 'CRLF' => ["\r\n"], 'CR' => ["\r"]])
    ->with(['unindented' => [''], 'indented' => ['    ']])
    ->with(['bare label' => [''], 'punctuation' => [';']]);

it('chooses unused doc labels independently for multiple literals', function () {
    $code = <<<'PHP'
<?php
$first = <<<'search'
?tableSearch=one
tableSearch
FILACHECK_URL_PARAMETERS
FILACHECK_URL_PARAMETERS_1
search;
$second = <<<search
tableSearch
unchanged
search;
PHP;
    $expected = <<<'PHP'
<?php
$first = <<<'FILACHECK_URL_PARAMETERS_2'
?search=one
search
FILACHECK_URL_PARAMETERS
FILACHECK_URL_PARAMETERS_1
FILACHECK_URL_PARAMETERS_2;
$second = <<<FILACHECK_URL_PARAMETERS
search
unchanged
FILACHECK_URL_PARAMETERS;
PHP;

    $this->assertCodeResolves($code);
    $violations = $this->scanCode(new DeprecatedUrlParametersRule, $code);
    $this->assertViolationCount(3, $violations);
    expect(array_filter($violations, fn ($violation) => $violation->silent))->toHaveCount(4);
    usort($violations, fn ($a, $b) => $a->startPos <=> $b->startPos);
    $previousEnd = 0;

    foreach ($violations as $violation) {
        $old = $violation->silent ? 'search' : 'tableSearch';
        expect($violation->startPos)->toBeGreaterThanOrEqual($previousEnd);
        expect($violation->endPos)->toBe($violation->startPos + strlen($old));
        expect(substr($code, $violation->startPos, strlen($old)))->toBe($old);
        $previousEnd = $violation->endPos;
    }

    $fixedCode = $this->scanAndFix(new DeprecatedUrlParametersRule, $code);

    expect($fixedCode)->toBe($expected);
    $this->assertCodeResolves($fixedCode);
    expect($this->scanCode(new DeprecatedUrlParametersRule, $fixedCode))->toBe([]);
});

it('keeps doc labels when a longer non-ASCII word starts a body line', function () {
    $code = "<?php\n\$value = <<<'search'\n?tableSearch=one\nsearché\nsearch;";
    $expected = "<?php\n\$value = <<<'search'\n?search=one\nsearché\nsearch;";
    $this->assertCodeResolves($code);
    $violations = $this->scanCode(new DeprecatedUrlParametersRule, $code);

    expect($violations)->toHaveCount(1);
    expect($violations[0]->silent)->toBeFalse();
    $fixedCode = $this->scanAndFix(new DeprecatedUrlParametersRule, $code);

    expect($fixedCode)->toBe($expected);
    $this->assertCodeResolves($fixedCode);
    expect($this->scanCode(new DeprecatedUrlParametersRule, $fixedCode))->toBe([]);
});

it('preserves doc delimiters without deprecated body parameters', function (string $quote, string $newline, string $indent) {
    $code = '<?php'.$newline.'$value = <<<'.$quote.'tableSearch'.$quote.$newline
        .$indent.'search'.$newline.$indent.'unchanged'.$newline.$indent.'tableSearch;';

    $this->assertCodeResolves($code);
    $this->assertNoViolations($this->scanCode(new DeprecatedUrlParametersRule, $code));

    $fixedCode = $this->scanAndFix(new DeprecatedUrlParametersRule, $code);

    expect($fixedCode)->toBe($code);
    $this->assertCodeResolves($fixedCode);
    $this->assertNoViolations($this->scanCode(new DeprecatedUrlParametersRule, $fixedCode));
})->with(['heredoc' => [''], 'nowdoc' => ["'"]])
    ->with(['LF' => ["\n"], 'CRLF' => ["\r\n"], 'CR' => ["\r"]])
    ->with(['unindented' => [''], 'indented' => ['    ']]);

it('fixes doc body parameters without renaming delimiters', function (string $quote, string $newline, string $indent) {
    $code = '<?php'.$newline.'$value = <<<'.$quote.'tableSearch'.$quote.$newline
        .$indent.'?tableSearch=one&tableSearch=two'.$newline.$indent.'tableSearch;';
    $expected = '<?php'.$newline.'$value = <<<'.$quote.'tableSearch'.$quote.$newline
        .$indent.'?search=one&search=two'.$newline.$indent.'tableSearch;';

    $this->assertCodeResolves($code);
    $violations = $this->scanCode(new DeprecatedUrlParametersRule, $code);

    $this->assertViolationCount(2, $violations);
    expect($violations[0]->startPos)->toBe(strpos($code, '?tableSearch') + 1);
    expect($violations[1]->startPos)->toBe(strpos($code, '&tableSearch') + 1);

    foreach ($violations as $violation) {
        expect($violation->endPos)->toBe($violation->startPos + strlen('tableSearch'));
        expect($violation->replacement)->toBe('search');
    }

    $fixedCode = $this->scanAndFix(new DeprecatedUrlParametersRule, $code);

    expect($fixedCode)->toBe($expected);
    $this->assertCodeResolves($fixedCode);
    $this->assertNoViolations($this->scanCode(new DeprecatedUrlParametersRule, $fixedCode));
})->with(['heredoc' => [''], 'nowdoc' => ["'"]])
    ->with(['LF' => ["\n"], 'CRLF' => ["\r\n"], 'CR' => ["\r"]])
    ->with(['unindented' => [''], 'indented' => ['    ']]);

it('fixes each complete deprecated parameter exactly once', function (string $old, string $new, string $quote) {
    $code = '<?php Resource::getUrl("index", ['.$quote.$old.$quote.' => "value"]);';
    $expected = '<?php Resource::getUrl("index", ['.$quote.$new.$quote.' => "value"]);';

    $violations = $this->scanCode(new DeprecatedUrlParametersRule, $code);

    $this->assertViolationCount(1, $violations);
    expect($violations[0]->startPos)->toBe(strpos($code, $old));
    expect($violations[0]->endPos)->toBe(strpos($code, $old) + strlen($old));
    expect($violations[0]->replacement)->toBe($new);

    $fixedCode = $this->scanAndFix(new DeprecatedUrlParametersRule, $code);

    expect($fixedCode)->toBe($expected);
    $this->assertCodeResolves($fixedCode);
    $this->assertNoViolations($this->scanCode(new DeprecatedUrlParametersRule, $fixedCode));
})->with([
    'relation manager' => ['activeRelationManager', 'relation'],
    'tab' => ['activeTab', 'tab'],
    'reordering' => ['isTableReordering', 'reordering'],
    'filters' => ['tableFilters', 'filters'],
    'grouping' => ['tableGrouping', 'grouping'],
    'grouping direction' => ['tableGroupingDirection', 'groupingDirection'],
    'search' => ['tableSearch', 'search'],
    'sort' => ['tableSort', 'sort'],
])->with([
    'single quotes' => ["'"],
    'double quotes' => ['"'],
]);

it('fixes prefix-sharing and repeated parameters with disjoint spans', function () {
    $code = <<<'PHP'
<?php
$url = '?tableGrouping=category&tableGroupingDirection=asc&tableGrouping=author&tableGroupingDirection=desc';
PHP;
    $expected = <<<'PHP'
<?php
$url = '?grouping=category&groupingDirection=asc&grouping=author&groupingDirection=desc';
PHP;

    $violations = $this->scanCode(new DeprecatedUrlParametersRule, $code);

    $this->assertViolationCount(4, $violations);
    $previousEnd = 0;

    foreach ($violations as $index => $violation) {
        $old = $index % 2 === 0 ? 'tableGrouping' : 'tableGroupingDirection';
        expect($violation->startPos)->toBe(strpos($code, $old, $previousEnd));
        expect($violation->startPos)->toBeGreaterThanOrEqual($previousEnd);
        expect(substr($code, $violation->startPos, $violation->endPos - $violation->startPos))->toBe($old);
        $previousEnd = $violation->endPos;
    }

    $fixedCode = $this->scanAndFix(new DeprecatedUrlParametersRule, $code);

    expect($fixedCode)->toBe($expected);
    $this->assertCodeResolves($fixedCode);
    $this->assertNoViolations($this->scanCode(new DeprecatedUrlParametersRule, $fixedCode));
});

it('renames URL query keys while preserving paths, values and fragments', function (string $url, string $expected, int $count, string $format) {
    $wrap = fn (string $value) => match ($format) {
        'single' => '<?php $url = '.var_export($value, true).';',
        'double' => '<?php $url = "'.$value.'";',
        'heredoc' => "<?php\n\$url = <<<URL\n".$value."\nURL;",
        'nowdoc' => "<?php\n\$url = <<<'URL'\n".$value."\nURL;",
    };
    $code = $wrap($url);

    $this->assertViolationCount($count, $this->scanCode(new DeprecatedUrlParametersRule, $code));
    $fixedCode = $this->scanAndFix(new DeprecatedUrlParametersRule, $code);

    expect($fixedCode)->toBe($wrap($expected));
    $this->assertCodeResolves($fixedCode);
    $this->assertNoViolations($this->scanCode(new DeprecatedUrlParametersRule, $fixedCode));
})->with([
    'search value' => ['/users?tableSearch=tableSearch', '/users?search=tableSearch', 1],
    'current key' => ['/users?search=tableSearch', '/users?search=tableSearch', 0],
    'repeated keys' => ['?tableSearch=tableSearch&tableSearch=tableGroupingDirection', '?search=tableSearch&search=tableGroupingDirection', 2],
    'overlapping names' => ['?tableGrouping=tableGroupingDirection&tableGroupingDirection=tableGrouping', '?grouping=tableGroupingDirection&groupingDirection=tableGrouping', 2],
    'embedded value' => ['?tableSearch=prefix-tableSearch=tableSort&activeTab=tableFilters', '?search=prefix-tableSearch=tableSort&tab=tableFilters', 2],
    'apostrophe in value' => ["/users?tableSearch=O'tableSearch", "/users?search=O'tableSearch", 1],
    'equals sign in path' => ['/users/filter=active?tableSearch=bob', '/users/filter=active?search=bob', 1],
    'deprecated name in path' => ['/tableSearch?activeTab=open', '/tableSearch?tab=open', 1],
    'fragment after query' => ['/users?tableSearch=bob#tableSearch', '/users?search=bob#tableSearch', 1],
    'fragment with query-like text' => ['/users#jump?tableSearch=bob&activeTab=open', '/users#jump?tableSearch=bob&activeTab=open', 0],
    'encoded filter brackets' => ['?tableFilters%5BtableSearch%5D=tableSort', '?filters%5BtableSearch%5D=tableSort', 1],
    'query continuation' => ['&tableSearch=a?activeTab=open&tableSort=name', '&search=a?activeTab=open&sort=name', 2],
    'bare query string' => ['tableFilters[status]=open&tableSort=name', 'filters[status]=open&sort=name', 2],
])->with(['single', 'double', 'heredoc', 'nowdoc']);

it('preserves escapes and fragment text that resembles a query', function () {
    $code = <<<'PHP'
<?php
$text = "\tableSort";
$url = "/users\x23fragment?tableSearch=bob";
PHP;

    $this->assertNoViolations($this->scanCode(new DeprecatedUrlParametersRule, $code));
    expect($this->scanAndFix(new DeprecatedUrlParametersRule, $code))->toBe($code);
});

it('leaves longer identifiers unchanged', function (string $name) {
    $code = '<?php $url = "?'.$name.'=value";';

    $this->assertNoViolations($this->scanCode(new DeprecatedUrlParametersRule, $code));
    expect($this->scanAndFix(new DeprecatedUrlParametersRule, $code))->toBe($code);
})->with([
    'letter prefix' => ['mytableGrouping'],
    'letter suffix' => ['tableGroupingCustom'],
    'underscore prefix' => ['_tableSearch'],
    'underscore suffix' => ['tableSearch_custom'],
    'digit prefix' => ['1activeTab'],
    'digit suffix' => ['activeTab2'],
]);

it('does not emit a source replacement for a decoded-only parameter name', function () {
    $code = <<<'PHP'
<?php
$url = "?\x74ableSearch=value";
PHP;

    $this->assertNoViolations($this->scanCode(new DeprecatedUrlParametersRule, $code));
    expect($this->scanAndFix(new DeprecatedUrlParametersRule, $code))->toBe($code);
    $this->assertCodeResolves($code);
});

it('preserves source byte offsets after escaped and multibyte text', function () {
    $code = <<<'PHP'
<?php
$url = "café\n?tableSearch=value&tableSearch=other";
PHP;
    $expected = <<<'PHP'
<?php
$url = "café\n?search=value&search=other";
PHP;

    $violations = $this->scanCode(new DeprecatedUrlParametersRule, $code);
    $this->assertViolationCount(2, $violations);

    $fixedCode = $this->scanAndFix(new DeprecatedUrlParametersRule, $code);

    expect($fixedCode)->toBe($expected);
    $this->assertCodeResolves($fixedCode);
    $this->assertNoViolations($this->scanCode(new DeprecatedUrlParametersRule, $fixedCode));
});

it('detects tableFilters in url() method', function () {
    $code = <<<'PHP'
<?php

class TestResource
{
    public function getUrl(): string
    {
        return $this->url().'?tableFilters[support_id][value]=123';
    }
}
PHP;

    $violations = $this->scanCode(new DeprecatedUrlParametersRule, $code);

    $this->assertViolationCount(1, $violations);
    $this->assertViolationContains('tableFilters', $violations);
});

it('detects activeRelationManager in getUrl() context', function () {
    $code = <<<'PHP'
<?php

class TestResource
{
    public function redirectToResource(): string
    {
        return Resource::getUrl('edit', ['record' => $id, 'activeRelationManager' => 'posts']);
    }
}
PHP;

    $violations = $this->scanCode(new DeprecatedUrlParametersRule, $code);

    $this->assertViolationCount(1, $violations);
    $this->assertViolationContains('activeRelationManager', $violations);
});

it('detects activeTab in query string', function () {
    $code = <<<'PHP'
<?php

class TestResource
{
    public function getUrl(): string
    {
        return $this->url().'?activeTab=settings';
    }
}
PHP;

    $violations = $this->scanCode(new DeprecatedUrlParametersRule, $code);

    $this->assertViolationCount(1, $violations);
    $this->assertViolationContains('activeTab', $violations);
});

it('passes when new parameter names are used', function () {
    $code = <<<'PHP'
<?php

class TestResource
{
    public function getUrls(): array
    {
        return [
            $this->url().'?filters[support_id][value]=123',
            Resource::getUrl('edit', ['record' => $id, 'relation' => 'posts']),
            $this->url().'?tab=settings',
            $this->url().'?reordering=true',
            $this->url().'?grouping=category',
            $this->url().'?groupingDirection=asc',
            $this->url().'?search=test',
            $this->url().'?sort=name',
        ];
    }
}
PHP;

    $violations = $this->scanCode(new DeprecatedUrlParametersRule, $code);

    $this->assertNoViolations($violations);
});

it('detects multiple different deprecated parameters in same file', function () {
    $code = <<<'PHP'
<?php

class TestResource
{
    public function getUrls(): array
    {
        return [
            $this->url().'?tableFilters[support_id][value]=123',
            $this->url().'?tableSearch=test',
            $this->url().'?activeTab=settings',
        ];
    }
}
PHP;

    $violations = $this->scanCode(new DeprecatedUrlParametersRule, $code);

    $this->assertViolationCount(3, $violations);
});

it('marks violations as fixable', function () {
    $code = <<<'PHP'
<?php

class TestResource
{
    public function getUrl(): string
    {
        return $this->url().'?tableFilters[support_id][value]=123';
    }
}
PHP;

    $violations = $this->scanCode(new DeprecatedUrlParametersRule, $code);

    $this->assertViolationIsFixable($violations);
});

it('fixes tableFilters to filters', function () {
    $code = <<<'PHP'
<?php

class TestResource
{
    public function getUrl(): string
    {
        return $this->url().'?tableFilters[support_id][value]=123';
    }
}
PHP;

    $fixedCode = $this->scanAndFix(new DeprecatedUrlParametersRule, $code);

    expect($fixedCode)->toContain('filters[support_id]');
    expect($fixedCode)->not->toContain('tableFilters[');
});

it('fixes activeRelationManager to relation', function () {
    $code = <<<'PHP'
<?php

class TestResource
{
    public function redirectToResource(): string
    {
        return Resource::getUrl('edit', ['record' => $id, 'activeRelationManager' => 'posts']);
    }
}
PHP;

    $fixedCode = $this->scanAndFix(new DeprecatedUrlParametersRule, $code);

    expect($fixedCode)->toContain("'relation' =>");
    expect($fixedCode)->not->toContain('activeRelationManager');
});

it('fixes multiple different deprecated parameters', function () {
    $code = <<<'PHP'
<?php

class TestResource
{
    public function getUrls(): array
    {
        return [
            $this->url().'?tableFilters[support_id][value]=123',
            $this->url().'?tableSearch=test',
            $this->url().'?activeTab=settings',
        ];
    }
}
PHP;

    $fixedCode = $this->scanAndFix(new DeprecatedUrlParametersRule, $code);

    expect($fixedCode)->toContain('filters[support_id]');
    expect($fixedCode)->toContain('search=test');
    expect($fixedCode)->toContain('tab=settings');
    expect($fixedCode)->not->toContain('tableFilters');
    expect($fixedCode)->not->toContain('tableSearch');
    expect($fixedCode)->not->toContain('activeTab');
});
