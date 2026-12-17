<?php

namespace Filacheck\Scanner;

use Filacheck\Rules\BladeRule;
use Filacheck\Rules\Rule;
use Filacheck\Support\Context;
use Filacheck\Support\PathIdentity;
use Filacheck\Support\Violation;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

class ResourceScanner
{
    private Parser $parser;

    /** @var Rule[] */
    private array $rules = [];

    public function __construct()
    {
        $this->parser = (new ParserFactory)->createForNewestSupportedVersion();
    }

    public function addRule(Rule $rule): self
    {
        $this->rules[] = $rule;

        return $this;
    }

    /**
     * @return Rule[]
     */
    public function getRules(): array
    {
        return $this->rules;
    }

    /**
     * @param  Rule[]|null  $rules  When provided, only these rules are applied to the scan
     * @return Violation[]
     */
    public function scan(string $path, ?string $basePath = null, ?array $rules = null): array
    {
        if (PathIdentity::hasSymlink($path)) {
            return [];
        }

        $violations = [];
        $files = $this->findPhpFiles($path);
        $effectiveRules = $rules ?? $this->rules;

        foreach ($files as $file) {
            $fileViolations = $this->scanFile($file, $basePath, $effectiveRules);
            $violations = array_merge($violations, $fileViolations);
        }

        return $violations;
    }

    /**
     * @return Violation[]
     */
    public function scanBladeFiles(string $directory, string $basePath): array
    {
        if (PathIdentity::hasSymlink($directory)) {
            return [];
        }

        $bladeRules = array_filter($this->rules, fn (Rule $rule) => $rule instanceof BladeRule);

        if (empty($bladeRules)) {
            return [];
        }

        $violations = [];
        $files = $this->findBladeFiles($directory);

        foreach ($files as $file) {
            $filePath = $file->getPathname();
            if (PathIdentity::hasSymlink($filePath)) {
                continue;
            }

            $code = file_get_contents($filePath);
            $context = new Context(
                file: $filePath,
                code: $code,
                basePath: $basePath,
            );

            foreach ($bladeRules as $rule) {
                $ruleViolations = $rule->checkBlade($context);
                foreach ($ruleViolations as $violation) {
                    $violation->rule = $rule->name();
                }
                $violations = array_merge($violations, $ruleViolations);
            }
        }

        return $violations;
    }

    /**
     * @return Violation[]
     */
    public function scanBladeFile(string $filePath, string $basePath): array
    {
        $bladeRules = array_filter($this->rules, fn (Rule $rule) => $rule instanceof BladeRule);

        if (empty($bladeRules) || PathIdentity::hasSymlink($filePath) || ! is_file($filePath)) {
            return [];
        }

        $code = file_get_contents($filePath);
        $context = new Context(
            file: $filePath,
            code: $code,
            basePath: $basePath,
        );

        $violations = [];

        foreach ($bladeRules as $rule) {
            $ruleViolations = $rule->checkBlade($context);
            foreach ($ruleViolations as $violation) {
                $violation->rule = $rule->name();
            }
            $violations = array_merge($violations, $ruleViolations);
        }

        return $violations;
    }

    /**
     * @return SplFileInfo[]
     */
    private function findBladeFiles(string $directory): array
    {
        if (! is_dir($directory)) {
            return [];
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php') && ! PathIdentity::hasSymlink($file->getPathname())) {
                $files[] = $file;
            }
        }

        return $files;
    }

    /**
     * @return SplFileInfo[]
     */
    private function findPhpFiles(string $path): array
    {
        if (PathIdentity::hasSymlink($path)) {
            return [];
        }

        if (is_file($path)) {
            if (pathinfo($path, PATHINFO_EXTENSION) === 'php') {
                return [new SplFileInfo($path)];
            }

            return [];
        }

        if (! is_dir($path)) {
            return [];
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php' && ! PathIdentity::hasSymlink($file->getPathname())) {
                $files[] = $file;
            }
        }

        return $files;
    }

    /**
     * @param  Rule[]  $rules
     * @return Violation[]
     */
    private function scanFile(SplFileInfo $file, ?string $basePath, array $rules): array
    {
        $filePath = $file->getPathname();
        if (PathIdentity::hasSymlink($filePath)) {
            return [];
        }

        $code = file_get_contents($filePath);

        // Make path relative to basePath if provided
        if ($basePath !== null && str_starts_with($filePath, $basePath)) {
            $filePath = substr($filePath, strlen($basePath) + 1);
        }

        try {
            $ast = $this->parser->parse($code);
        } catch (Throwable) {
            return [];
        }

        if ($ast === null) {
            return [];
        }

        $context = new Context(
            file: $filePath,
            code: $code,
            basePath: $basePath,
            imports: $this->collectImports($ast),
        );

        $violations = [];

        $traverser = new NodeTraverser;
        $traverser->addVisitor(new NameResolver);
        $traverser->addVisitor(new class($rules, $context, $violations) extends NodeVisitorAbstract
        {
            public function __construct(
                private array $rules,
                private Context $context,
                private array &$violations,
            ) {}

            public function enterNode(Node $node): ?int
            {
                foreach ($this->rules as $rule) {
                    $ruleViolations = $rule->check($node, $this->context);
                    foreach ($ruleViolations as $violation) {
                        $violation->rule = $rule->name();
                    }
                    $this->violations = array_merge($this->violations, $ruleViolations);
                }

                return null;
            }
        });

        try {
            $traverser->traverse($ast);
        } catch (Error) {
            // The name resolver rejects files PHP itself would refuse to load,
            // e.g. two imports sharing a short name. Skip them like parse errors.
            return [];
        }

        return $violations;
    }

    /**
     * @param  Node[]  $ast
     * @return array<string, array{name: string, alias: string, startPos: ?int, endPos: ?int}>
     */
    private function collectImports(array $ast): array
    {
        $imports = [];

        $useNodes = (new NodeFinder)->find(
            $ast,
            fn (Node $node) => $node instanceof Use_ || $node instanceof GroupUse,
        );

        foreach ($useNodes as $useNode) {
            foreach ($useNode->uses as $use) {
                $type = $useNode->type !== Use_::TYPE_UNKNOWN ? $useNode->type : $use->type;

                if ($type !== Use_::TYPE_NORMAL) {
                    continue;
                }

                $isGroup = $useNode instanceof GroupUse;
                $alias = $use->getAlias()->toString();

                $imports[strtolower($alias)] = [
                    'name' => $isGroup
                        ? $useNode->prefix->toString().'\\'.$use->name->toString()
                        : $use->name->toString(),
                    'alias' => $alias,
                    'startPos' => $isGroup ? null : $use->name->getStartFilePos(),
                    'endPos' => $isGroup ? null : $use->name->getEndFilePos() + 1,
                ];
            }
        }

        return $imports;
    }
}
