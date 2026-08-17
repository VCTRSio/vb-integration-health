<?php

declare(strict_types=1);

/**
 * plugin-lint.php — safety-kit enforcement gate for the vb-integration-health plugin.
 *
 * Dependency-free (pure PHP + standard extensions). Enforces the two rules
 * that keep a shipped plugin inside the platform's safety envelope:
 *
 *   1. Tenant-RLS migrations — every migration that creates a table carrying
 *      a tenant_id column must ALSO carry the fail-closed RLS block:
 *      ENABLE ROW LEVEL SECURITY, a REAL FORCE ROW LEVEL SECURITY (the
 *      NO FORCE teardown in down() does not count), a tenant_isolation
 *      CREATE POLICY, and the app.tenant_id GUC predicate. Migrations that
 *      create no tenant table are skipped.
 *
 *   2. Cross-plugin import boundary — src/ code may not `use` another
 *      plugin's internals (Vctrs\Plugins\<Other>\...), except published
 *      *Directory seams, and may not import core Eloquent models
 *      (App\Models\...), which bypass the core seams.
 *
 * Usage (from the plugin repo root):
 *
 *   php tools/plugin-lint.php
 *
 * Exit 0 if clean, 1 if one or more violations are found. Fail-closed: a
 * missing or unparseable manifest.json is itself a violation.
 */

const RULE_RLS = 'tenant-rls (fail-closed RLS on tenant-table migrations)';
const RULE_IMPORTS = 'import-boundary (no cross-plugin or core-model imports)';

$root = dirname(__DIR__);

/** @var array<string, list<string>> violation lines grouped by rule header */
$violations = [];

function violation(string $rule, string $message): void
{
    global $violations;
    $violations[$rule][] = $message;
}

// ─── Rule 1: tenant-RLS migrations ──────────────────────────────────────────

$migrations = glob($root.'/database/migrations/*_create_*_table.php') ?: [];
sort($migrations);

foreach ($migrations as $migration) {
    $name = basename($migration);
    $text = file_get_contents($migration);

    if ($text === false) {
        violation(RULE_RLS, $name.': could not read file');

        continue;
    }

    // A tenant table is one whose create block defines a tenant_id column.
    // Migrations that create no tenant table legitimately carry no RLS.
    if (! str_contains($text, "('tenant_id')")) {
        continue;
    }

    if (! str_contains($text, 'ENABLE ROW LEVEL SECURITY')) {
        violation(RULE_RLS, $name.': missing ENABLE ROW LEVEL SECURITY');
    }

    // A REAL force: strip every NO FORCE occurrence first, so the teardown in
    // down() (or a file carrying ONLY "NO FORCE") cannot satisfy a loose grep.
    $withoutNoForce = str_replace('NO FORCE ROW LEVEL SECURITY', '', $text);
    if (! str_contains($withoutNoForce, 'FORCE ROW LEVEL SECURITY')) {
        violation(RULE_RLS, $name.': missing FORCE ROW LEVEL SECURITY (NO FORCE alone does not count)');
    }

    if (! str_contains($text, 'CREATE POLICY') || ! str_contains($text, 'tenant_isolation')) {
        violation(RULE_RLS, $name.': missing CREATE POLICY ... tenant_isolation');
    }

    if (! str_contains($text, 'app.tenant_id')) {
        violation(RULE_RLS, $name.": missing app.tenant_id predicate (current_setting('app.tenant_id', ...))");
    }
}

// ─── Rule 2: cross-plugin import boundary ───────────────────────────────────

/**
 * Self-namespace root from manifest.json's provider FQCN:
 * Vctrs\Plugins\<Pascal>\<Pascal>ServiceProvider → Vctrs\Plugins\<Pascal>.
 * Returns null (after recording a violation) when it cannot be determined —
 * fail-closed, per the safety-kit contract.
 */
function selfNamespaceRoot(string $root): ?string
{
    $manifestPath = $root.'/manifest.json';

    if (! is_file($manifestPath)) {
        violation(RULE_IMPORTS, 'manifest.json: not found — cannot determine plugin namespace (fail-closed)');

        return null;
    }

    $manifest = json_decode((string) file_get_contents($manifestPath), true);
    if (! is_array($manifest)) {
        violation(RULE_IMPORTS, 'manifest.json: not valid JSON — cannot determine plugin namespace (fail-closed)');

        return null;
    }

    $provider = $manifest['provider'] ?? null;
    if (! is_string($provider) || $provider === '') {
        violation(RULE_IMPORTS, 'manifest.json: missing "provider" FQCN — cannot determine plugin namespace (fail-closed)');

        return null;
    }

    $segments = explode('\\', $provider);
    if (count($segments) < 3) {
        violation(RULE_IMPORTS, 'manifest.json: provider "'.$provider.'" is not a Vctrs\\Plugins\\<Pascal>\\... FQCN (fail-closed)');

        return null;
    }

    return implode('\\', array_slice($segments, 0, 3));
}

/**
 * Whether importing $fqcn from this plugin's src/ violates the boundary.
 */
function isForbiddenImport(string $fqcn, string $selfRoot): bool
{
    if (str_starts_with($fqcn, 'App\\Models\\')) {
        return true; // core Eloquent model — bypasses the core seams
    }

    if (! str_starts_with($fqcn, 'Vctrs\\Plugins\\')) {
        return false; // App\Support\*, App\Plugins\*, Illuminate\*, third-party — allowed
    }

    $segments = explode('\\', $fqcn);
    $importRoot = implode('\\', array_slice($segments, 0, 3));

    if ($importRoot === $selfRoot) {
        return false; // the plugin's own namespace
    }

    // Published cross-domain seams are the one sanctioned crossing.
    return ! str_ends_with((string) end($segments), 'Directory');
}

/** @return list<string> every .php file under $dir, sorted, as absolute paths */
function phpFilesUnder(string $dir): array
{
    if (! is_dir($dir)) {
        return [];
    }

    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
    );

    foreach ($iterator as $file) {
        if ($file->isFile() && str_ends_with($file->getPathname(), '.php')) {
            $files[] = $file->getPathname();
        }
    }

    sort($files);

    return $files;
}

$selfRoot = selfNamespaceRoot($root);

if ($selfRoot !== null) {
    // Matches `use Foo\Bar;`, `use Foo\Bar as Baz;`, and grouped
    // `use Foo\Bar\{A, B as C};`. Capture 1 flags function/const imports
    // (skipped — not class imports); 'fqcn' is the leading FQCN and 'group'
    // the member list of a grouped import.
    $usePattern = '/^\s*use\s+(function\s+|const\s+)?\\\\?'
        .'(?<fqcn>[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*)'
        .'(?:\\\\\{(?<group>[^}]*)\})?'
        .'\s*(?:as\s+[A-Za-z_][A-Za-z0-9_]*)?\s*;/';

    foreach (phpFilesUnder($root.'/src') as $file) {
        $relative = substr($file, strlen($root) + 1);
        $lines = file($file, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            violation(RULE_IMPORTS, $relative.': could not read file');

            continue;
        }

        foreach ($lines as $index => $line) {
            if (preg_match($usePattern, $line, $m) !== 1 || $m[1] !== '') {
                continue;
            }

            $lineNo = $index + 1;
            $prefix = $m['fqcn'];

            // Expand grouped imports to full FQCNs; a plain import is its own FQCN.
            $imported = [];
            if (($m['group'] ?? '') !== '') {
                foreach (explode(',', $m['group']) as $member) {
                    $member = trim((string) preg_replace('/\s+as\s+[A-Za-z_][A-Za-z0-9_]*\s*$/', '', trim($member)));
                    if ($member !== '') {
                        $imported[] = $prefix.'\\'.ltrim($member, '\\');
                    }
                }
            } else {
                $imported[] = $prefix;
            }

            foreach ($imported as $fqcn) {
                if (isForbiddenImport($fqcn, $selfRoot)) {
                    violation(RULE_IMPORTS, $relative.':'.$lineNo.': '.trim($line).' (forbidden import: '.$fqcn.')');
                }
            }
        }
    }
}

// ─── Report ─────────────────────────────────────────────────────────────────

$total = 0;
foreach ($violations as $rule => $messages) {
    fwrite(STDERR, '['.$rule.']'.PHP_EOL);
    foreach ($messages as $message) {
        fwrite(STDERR, '  '.$message.PHP_EOL);
        $total++;
    }
}

if ($total > 0) {
    fwrite(STDERR, 'plugin-lint: '.$total.' violation(s)'.PHP_EOL);
    exit(1);
}

echo 'plugin-lint: clean — no violations.'.PHP_EOL;
exit(0);
