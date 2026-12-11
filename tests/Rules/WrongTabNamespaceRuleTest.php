<?php

use Filacheck\Rules\WrongTabNamespaceRule;

it('detects wrong Filament\Schemas\Components\Tab import', function () {
    $code = <<<'PHP'
<?php

use Filament\Schemas\Components\Tab;

class TestResource
{
    public function form(): void
    {
        Tab::make('Settings');
    }
}
PHP;

    $violations = $this->scanCode(new WrongTabNamespaceRule, $code);

    $this->assertViolationCount(1, $violations);
    $this->assertViolationContains('Wrong namespace', $violations);
});

it('passes with correct Filament\Schemas\Components\Tabs\Tab import', function () {
    $code = <<<'PHP'
<?php

use Filament\Schemas\Components\Tabs\Tab;

class TestResource
{
    public function form(): void
    {
        Tab::make('Settings');
    }
}
PHP;

    $violations = $this->scanCode(new WrongTabNamespaceRule, $code);

    $this->assertNoViolations($violations);
});

it('fixes wrong namespace to correct one', function () {
    $code = <<<'PHP'
<?php

use Filament\Schemas\Components\Tab;

class TestResource
{
    public function form(): void
    {
        Tab::make('Settings');
    }
}
PHP;

    $fixedCode = $this->scanAndFix(new WrongTabNamespaceRule, $code);

    expect($fixedCode)->toContain('use Filament\Schemas\Components\Tabs\Tab;');
    expect($fixedCode)->not->toContain('use Filament\Schemas\Components\Tab;');
});

it('detects v3-style Tabs\Tab::make() and fixes to Tab::make()', function () {
    $code = <<<'PHP'
<?php

use Filament\Schemas\Components\Tabs;

class TestResource
{
    public function form(): void
    {
        Tabs\Tab::make('Settings');
    }
}
PHP;

    $violations = $this->scanCode(new WrongTabNamespaceRule, $code);

    $this->assertViolationCount(1, $violations);
    $this->assertViolationContains('Tabs\Tab::make()', $violations);

    $fixedCode = $this->scanAndFix(new WrongTabNamespaceRule, $code);

    expect($fixedCode)->toContain('Tab::make(');
    expect($fixedCode)->not->toContain('Tabs\Tab::make(');
    expect($fixedCode)->toContain('use Filament\Schemas\Components\Tabs\Tab;');
});

it('reports a missing Tab import visibly and fixes it when Tab::make() is used without an import', function () {
    $code = <<<'PHP'
<?php

use Filament\Schemas\Components\Tabs;

class TestResource
{
    public function form(): void
    {
        Tab::make('Settings');
    }
}
PHP;

    $violations = $this->scanCode(new WrongTabNamespaceRule, $code);

    // A standalone missing import is the file's only finding, so it is reported
    // visibly (not a hidden supporting change) and fails the scan.
    $this->assertViolationCount(1, $violations);
    $this->assertViolationContains('Missing import', $violations);

    $fixedCode = $this->scanAndFix(new WrongTabNamespaceRule, $code);

    expect($fixedCode)->toContain('use Filament\Schemas\Components\Tabs\Tab;');
});

it('does not report violation when correct import and Tab::make() usage', function () {
    $code = <<<'PHP'
<?php

use Filament\Schemas\Components\Tabs\Tab;

class TestResource
{
    public function form(): void
    {
        Tab::make('Settings');
        Tab::make('Advanced');
    }
}
PHP;

    $violations = $this->scanCode(new WrongTabNamespaceRule, $code);

    $this->assertNoViolations($violations);
});

it('detects v3 Forms\Components\Tab import and fixes it', function () {
    $code = <<<'PHP'
<?php

use Filament\Forms\Components\Tab;

class TestResource
{
    public function form(): void
    {
        Tab::make('Settings');
    }
}
PHP;

    $violations = $this->scanCode(new WrongTabNamespaceRule, $code);

    $this->assertViolationCount(1, $violations);
    $this->assertViolationContains('Wrong namespace', $violations);

    $fixedCode = $this->scanAndFix(new WrongTabNamespaceRule, $code);

    expect($fixedCode)->toContain('use Filament\Schemas\Components\Tabs\Tab;');
    expect($fixedCode)->not->toContain('use Filament\Forms\Components\Tab;');
});

it('detects v3 Forms\Components\Tabs\Tab import and fixes it', function () {
    $code = <<<'PHP'
<?php

use Filament\Forms\Components\Tabs\Tab;

class TestResource
{
    public function form(): void
    {
        Tab::make('Settings');
    }
}
PHP;

    $violations = $this->scanCode(new WrongTabNamespaceRule, $code);

    $this->assertViolationCount(1, $violations);
    $this->assertViolationContains('Wrong namespace', $violations);

    $fixedCode = $this->scanAndFix(new WrongTabNamespaceRule, $code);

    expect($fixedCode)->toContain('use Filament\Schemas\Components\Tabs\Tab;');
    expect($fixedCode)->not->toContain('use Filament\Forms\Components\Tabs\Tab;');
});

it('ignores non-Filament Tab imports', function () {
    $code = <<<'PHP'
<?php

use App\Models\Tab;

class TestResource
{
    public function form(): void
    {
        Tab::make('Settings');
    }
}
PHP;

    $violations = $this->scanCode(new WrongTabNamespaceRule, $code);

    $this->assertNoViolations($violations);
});

it('marks all violations as fixable', function () {
    $code = <<<'PHP'
<?php

use Filament\Schemas\Components\Tab;

class TestResource
{
    public function form(): void
    {
        Tab::make('Settings');
    }
}
PHP;

    $violations = $this->scanCode(new WrongTabNamespaceRule, $code);

    $this->assertViolationIsFixable($violations);
});

it('requires a manual fix for Tabs\Tab::make() when Tab is imported from an unrelated class', function () {
    $code = <<<'PHP'
<?php

namespace App\Filament;

use App\Support\Tab;
use Filament\Schemas\Components\Tabs;

class TestResource
{
    public function tabs(): array
    {
        return [Tabs\Tab::make('General')];
    }
}
PHP;

    $violations = $this->scanCode(new WrongTabNamespaceRule, $code);

    $this->assertViolationCount(1, $violations);
    expect($violations[0]->isFixable)->toBeFalse();
    expect($violations[0]->suggestion)->toContain('App\Support\Tab');

    expect($this->scanAndFix(new WrongTabNamespaceRule, $code))->toBe($code);
});

it('does not add a second Tab import when a legacy Filament Tab import is renamed', function () {
    $code = <<<'PHP'
<?php

namespace App\Filament;

use Filament\Forms\Components\Tabs;
use Filament\Forms\Components\Tabs\Tab;

class TestResource
{
    public function tabs(): array
    {
        return [Tabs\Tab::make('General'), Tab::make('Other')];
    }
}
PHP;

    $fixedCode = $this->scanAndFix(new WrongTabNamespaceRule, $code);

    expect(substr_count($fixedCode, 'use Filament\Schemas\Components\Tabs\Tab;'))->toBe(1);
    $this->assertCodeResolves($fixedCode);
});

/**
 * Force Windows-style CRLF line endings regardless of how git checked the
 * fixture out, so the test exercises the real CRLF path on every platform.
 */
function toCrlf(string $code): string
{
    return str_replace("\n", "\r\n", str_replace(["\r\n", "\r"], "\n", $code));
}

it('adds the Tab import below the namespace on a CRLF file with an existing import', function () {
    // A missing Tab import added by --fix must land below the namespace and the
    // file must still parse. On CRLF the fixer used to fail its `use ...;\n`
    // match (the line ends `;\r\n`), fall through to the `<?php` anchor, and
    // insert the import ABOVE the namespace - invalid PHP, while the CLI still
    // reported success.
    $code = toCrlf(<<<'PHP'
<?php

namespace App\Filament\Resources;

use Filament\Resources\Resource;

class FooResource extends Resource
{
    public function form(): void
    {
        Tab::make('Details');
    }
}
PHP);

    $fixedCode = $this->scanAndFix(new WrongTabNamespaceRule, $code);

    expect($fixedCode)->toContain('use Filament\Schemas\Components\Tabs\Tab;');
    expect(strpos($fixedCode, 'use Filament\Schemas\Components\Tabs\Tab;'))
        ->toBeGreaterThan(strpos($fixedCode, 'namespace App\Filament\Resources;'));
    $this->assertCodeResolves($fixedCode);
});

it('adds the Tab import below the namespace when the file has no imports (LF and CRLF)', function (string $eol) {
    // Even with LF, a namespaced file with no existing imports anchored on
    // `<?php` and put the new import above the namespace. The import must land
    // after the namespace declaration.
    $code = <<<'PHP'
<?php

namespace App\Filament\Resources;

class FooResource
{
    public function form(): void
    {
        Tab::make('Details');
    }
}
PHP;

    $code = $eol === "\r\n" ? toCrlf($code) : $code;

    $fixedCode = $this->scanAndFix(new WrongTabNamespaceRule, $code);

    expect($fixedCode)->toContain('use Filament\Schemas\Components\Tabs\Tab;');
    expect(strpos($fixedCode, 'use Filament\Schemas\Components\Tabs\Tab;'))
        ->toBeGreaterThan(strpos($fixedCode, 'namespace App\Filament\Resources;'));
    $this->assertCodeResolves($fixedCode);
})->with(['LF' => "\n", 'CRLF' => "\r\n"]);
