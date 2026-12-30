<?php

use Filacheck\Rules\DeprecatedFilterFormRule;

it('detects schema method on filters', function () {
    $code = <<<'PHP'
<?php

use Filament\Tables\Filters\Filter;

class TestResource
{
    public function filters(): array
    {
        return [
            Filter::make('status')
                ->schema([
                    Select::make('value'),
                ]),
        ];
    }
}
PHP;

    $violations = $this->scanCode(new DeprecatedFilterFormRule('5.11.2.0'), $code);

    $this->assertViolationCount(1, $violations);
    $this->assertViolationContains('schema()', $violations);
});

it('passes when form is used instead of schema', function () {
    $code = <<<'PHP'
<?php

use Filament\Tables\Filters\Filter;

class TestResource
{
    public function filters(): array
    {
        return [
            Filter::make('status')
                ->form([
                    Select::make('value'),
                ]),
        ];
    }
}
PHP;

    $violations = $this->scanCode(new DeprecatedFilterFormRule('5.11.2.0'), $code);

    $this->assertNoViolations($violations);
});

it('detects schema method on SelectFilter', function () {
    $code = <<<'PHP'
<?php

use Filament\Tables\Filters\SelectFilter;

class TestResource
{
    public function filters(): array
    {
        return [
            SelectFilter::make('type')->schema([]),
        ];
    }
}
PHP;

    $violations = $this->scanCode(new DeprecatedFilterFormRule('5.11.2.0'), $code);

    $this->assertViolationCount(1, $violations);
});

it('ignores schema method on non-filter classes', function () {
    $code = <<<'PHP'
<?php

class TestResource
{
    public function something(): array
    {
        return NotAFilter::make()->schema([]);
    }
}
PHP;

    $violations = $this->scanCode(new DeprecatedFilterFormRule('5.11.2.0'), $code);

    $this->assertNoViolations($violations);
});

it('marks violations as fixable', function () {
    $code = <<<'PHP'
<?php

use Filament\Tables\Filters\Filter;

class TestResource
{
    public function filters(): array
    {
        return [
            Filter::make('status')->schema([]),
        ];
    }
}
PHP;

    $violations = $this->scanCode(new DeprecatedFilterFormRule('5.11.2.0'), $code);

    $this->assertViolationIsFixable($violations);
});

it('fixes schema to form', function () {
    $code = <<<'PHP'
<?php

use Filament\Tables\Filters\Filter;

class TestResource
{
    public function filters(): array
    {
        return [
            Filter::make('status')->schema([]),
        ];
    }
}
PHP;

    $fixedCode = $this->scanAndFix(new DeprecatedFilterFormRule('5.11.2.0'), $code);

    expect($fixedCode)->toContain('->form([])');
    expect($fixedCode)->not->toContain('->schema([])');
});

it('detects $this->schema() in a class extending Filter', function () {
    $code = <<<'PHP'
<?php

use Filament\Tables\Filters\Filter;

class StatusFilter extends Filter
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->schema([
            Select::make('value'),
        ]);
    }
}
PHP;

    $violations = $this->scanCode(new DeprecatedFilterFormRule('5.11.2.0'), $code);

    $this->assertViolationCount(1, $violations);
    $this->assertViolationContains('schema()', $violations);
});

it('detects $this->query()->schema() chained in a class extending SelectFilter', function () {
    $code = <<<'PHP'
<?php

use Filament\Tables\Filters\SelectFilter;

class StatusFilter extends SelectFilter
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->query(fn () => null)
            ->schema([
                Select::make('value'),
            ]);
    }
}
PHP;

    $violations = $this->scanCode(new DeprecatedFilterFormRule('5.11.2.0'), $code);

    $this->assertViolationCount(1, $violations);
    $this->assertViolationContains('schema()', $violations);
});

it('ignores $this->schema() in a class that does not extend a filter class', function () {
    $code = <<<'PHP'
<?php

class SomeComponent extends Component
{
    protected function setUp(): void
    {
        $this->schema([]);
    }
}
PHP;

    $violations = $this->scanCode(new DeprecatedFilterFormRule('5.11.2.0'), $code);

    $this->assertNoViolations($violations);
});

it('fixes $this->schema() to $this->form() in custom filter classes', function () {
    $code = <<<'PHP'
<?php

use Filament\Tables\Filters\Filter;

class StatusFilter extends Filter
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->schema([
            Select::make('value'),
        ]);
    }
}
PHP;

    $fixedCode = $this->scanAndFix(new DeprecatedFilterFormRule('5.11.2.0'), $code);

    expect($fixedCode)->toContain('$this->form([');
    expect($fixedCode)->not->toContain('$this->schema([');
});

it('only flags schema on Filament versions where it is deprecated', function (string $version, int $expected) {
    $code = <<<'PHP'
<?php

use Filament\Tables\Filters\Filter;

Filter::make('status')->schema([]);
PHP;

    $this->assertViolationCount($expected, $this->scanCode(new DeprecatedFilterFormRule($version), $code));
})->with([
    '4.0.0' => ['4.0.0.0', 0],
    '4.16.1' => ['4.16.1.0', 0],
    '4.16.2' => ['4.16.2.0', 1],
    '4.17.7' => ['4.17.7.0', 1],
    '5.0.0' => ['5.0.0.0', 0],
    '5.11.1' => ['5.11.1.0', 0],
    '5.11.2' => ['5.11.2.0', 1],
    '5.12.7' => ['5.12.7.0', 1],
    '4.x-dev' => ['4.9999999.9999999.9999999-dev', 1],
    '5.x-dev' => ['5.9999999.9999999.9999999-dev', 1],
    'dev-main' => ['dev-main', 1],
]);

it('never flags form on filters', function (string $version) {
    $code = <<<'PHP'
<?php

use Filament\Tables\Filters\Filter;

Filter::make('status')->form([]);
PHP;

    $this->assertNoViolations($this->scanCode(new DeprecatedFilterFormRule($version), $code));
})->with(['4.0.0.0', '4.17.7.0', '5.0.0.0', '5.12.7.0']);

it('detects schema on every built-in filter class', function (string $filter) {
    $code = "<?php\n\nuse Filament\\Tables\\Filters\\{$filter};\n\n{$filter}::make('status')->schema([]);\n";

    $this->assertViolationCount(1, $this->scanCode(new DeprecatedFilterFormRule('5.11.2.0'), $code));
})->with(['Filter', 'SelectFilter', 'MultiSelectFilter', 'TernaryFilter', 'TrashedFilter', 'QueryBuilder']);

it('leaves schema on nested components and actions untouched', function () {
    $code = <<<'PHP'
<?php

use Filament\Actions\Action;
use Filament\Schemas\Components\Section;
use Filament\Tables\Filters\Filter;

Filter::make('status')->schema([
    Section::make()->schema([
        Action::make('pick')->schema([]),
    ]),
]);
PHP;

    $fixedCode = $this->scanAndFix(new DeprecatedFilterFormRule('5.11.2.0'), $code);

    expect($fixedCode)->toBe(str_replace("Filter::make('status')->schema(", "Filter::make('status')->form(", $code));
});
