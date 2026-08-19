<?php

namespace Jegjessing\NplusoneAutofix\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Reads rows from the configured warnings table (populated by an N+1
 * runtime detector), asks Claude to propose a fix for each, applies the
 * patch in-place, and removes the warning row.
 *
 * Designed to be run manually from the project root:
 *
 *     php artisan nplusone:autofix
 *
 * After running, review `git diff` and the test suite before committing.
 */
class AutoFixNplusOneCommand extends Command
{
    protected $signature = 'nplusone:autofix
        {--dry-run : Print the proposed patch but do not modify files or delete rows}
        {--id= : Only fix the warning with this id (skips the loop)}
        {--model= : Override the Claude model (defaults to nplusone-autofix.anthropic.model)}
        {--base-path= : Local project root to resolve stored (e.g. production) paths against; defaults to base_path()}';

    protected $description = 'Asks Claude to fix each row in the N+1 warnings table, applies the patch, and removes the row';

    public function handle(): int
    {
        $apiKey = config('nplusone-autofix.anthropic.api_key');
        if (! $apiKey) {
            $this->error('ANTHROPIC_API_KEY is not set. Add it to .env and try again.');

            return self::FAILURE;
        }

        $model = $this->option('model') ?: config('nplusone-autofix.anthropic.model');
        $dryRun = (bool) $this->option('dry-run');
        $table = config('nplusone-autofix.table');

        $query = DB::table($table);
        if ($id = $this->option('id')) {
            $query->where('id', $id);
        }
        $warnings = $query->orderBy('id')->get();

        if ($warnings->isEmpty()) {
            $this->info('No warnings to fix.');

            return self::SUCCESS;
        }

        $this->info(sprintf('%d warning(s) to fix using %s%s', $warnings->count(), $model, $dryRun ? ' (dry-run)' : ''));

        $fixed = 0;
        $failed = 0;
        foreach ($warnings as $warning) {
            $this->line('');
            $this->line("---- warning #{$warning->id} ----");
            $this->line('  location: '.$warning->location);
            $this->line('  sql:      '.Str::limit($warning->sql, 120));

            try {
                if ($this->fixOne($warning, $model, $dryRun, $apiKey)) {
                    $fixed++;
                } else {
                    $failed++;
                }
            } catch (\Throwable $e) {
                $failed++;
                $this->error('  unexpected error: '.$e->getMessage());
            }
        }

        $this->line('');
        $this->info("Done. fixed=$fixed failed=$failed total={$warnings->count()}");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Returns true when the warning was successfully patched (and removed).
     */
    private function fixOne(object $warning, string $model, bool $dryRun, string $apiKey): bool
    {
        [$file, $line] = $this->parseLocation($warning->location);
        $file = $file ? $this->localizePath($file) : null;
        if (! $file) {
            $base = $this->option('base-path') ?: base_path();
            $this->error("  cannot locate source file for {$warning->location} (looked under {$base})");

            return false;
        }

        // Hand Claude the *local* path so the patch it returns edits a file we can read.
        $localLocation = $file.':'.$line;

        $source = file_get_contents($file);
        $context = $this->extractContext($source, $line, 60);

        $patch = $this->askClaudeForPatch($warning, $file, $localLocation, $context, $model, $apiKey);
        if (! $patch) {
            $this->error('  Claude did not return a usable patch.');

            return false;
        }

        $this->line('  proposed file:    '.$patch['file']);
        $this->line('  explanation:      '.Str::limit($patch['explanation'] ?? '', 200));

        if (! is_readable($patch['file'])) {
            $this->error('  Claude pointed at a file we cannot read: '.$patch['file']);

            return false;
        }
        $target = file_get_contents($patch['file']);
        if (! str_contains($target, $patch['search'])) {
            $this->error('  Claude\'s `search` text was not found verbatim in the target file. Skipping.');

            return false;
        }

        if ($dryRun) {
            $this->line('  --- search ---');
            $this->line($this->indent($patch['search']));
            $this->line('  --- replace ---');
            $this->line($this->indent($patch['replace']));
            $this->line('  (dry-run: not writing, not deleting row)');

            return true;
        }

        $patched = str_replace($patch['search'], $patch['replace'], $target, $count);
        if ($count !== 1) {
            $this->error("  search string was non-unique ($count matches); skipping for safety.");

            return false;
        }
        file_put_contents($patch['file'], $patched);
        $this->info('  patched '.$patch['file']);

        DB::table(config('nplusone-autofix.table'))->where('id', $warning->id)->delete();
        $this->info("  removed warning #{$warning->id}");

        return true;
    }

    /**
     * Split "/var/www/html/app/Models/Post.php:241" into [path, line].
     *
     * @return array{0: ?string, 1: ?int}
     */
    private function parseLocation(string $location): array
    {
        if (! preg_match('/^(.+):(\d+)$/', $location, $m)) {
            return [null, null];
        }

        return [$m[1], (int) $m[2]];
    }

    /**
     * Stored locations are absolute paths from whatever host recorded the
     * warning (production is `/var/www/html/...`). When the fixer runs
     * anywhere else that path won't exist, so re-anchor it on the local
     * project root by finding the first configured top-level directory
     * segment.
     *
     * Returns a readable local path, or null when the file can't be found.
     */
    private function localizePath(string $path): ?string
    {
        // Same environment that recorded the warning — nothing to remap.
        if (is_readable($path)) {
            return $path;
        }

        $base = rtrim($this->option('base-path') ?: base_path(), '/');
        $roots = config('nplusone-autofix.source_roots');

        $segments = explode('/', ltrim($path, '/'));
        foreach ($segments as $i => $segment) {
            if (! in_array($segment, $roots, true)) {
                continue;
            }
            $candidate = $base.'/'.implode('/', array_slice($segments, $i));
            if (is_readable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Slice a window of source around the offending line so the prompt
     * stays small. Returns lines numbered like Read tool output.
     */
    private function extractContext(string $source, int $line, int $window): string
    {
        $lines = explode("\n", $source);
        $start = max(0, $line - $window);
        $end = min(count($lines), $line + $window);
        $out = [];
        for ($i = $start; $i < $end; $i++) {
            $out[] = sprintf('%5d | %s', $i + 1, $lines[$i]);
        }

        return implode("\n", $out);
    }

    /**
     * Returns ['file' => ..., 'search' => ..., 'replace' => ..., 'explanation' => ...]
     * or null if Claude declined / returned malformed JSON.
     */
    private function askClaudeForPatch(object $warning, string $file, string $location, string $context, string $model, string $apiKey): ?array
    {
        $system = <<<'TXT'
You are a Laravel/Eloquent expert. You will receive an N+1 query warning
captured by a runtime detector and a window of source code around the
offending line. Propose a minimal, surgical fix.

Return ONLY a single JSON object — no prose, no markdown fences — with
exactly these keys:

  file        absolute path of the file you want to edit
  search      an exact substring that currently exists in `file` (must be
              unique within the file). Include enough surrounding context
              to make it unambiguous. Preserve every space and newline.
  replace     the new substring that should replace `search`.
  explanation one short sentence on what changed and why.

Rules:
- Prefer adding/using Eloquent relations and `with(...)` eager-loading.
- Do not invent relations that aren't already on the model unless the
  fix obviously requires it; if it does, your `search`/`replace` may add
  the relation method too.
- Keep the patch tiny. Do not reformat unrelated code.
- If you cannot fix the issue confidently, return {"abort": true}.
TXT;

        $user = "N+1 warning:\n"
            ."  sql:      {$warning->sql}\n"
            ."  location: {$location}\n\n"
            ."Source window from {$file}:\n"
            ."```php\n{$context}\n```\n";

        $response = Http::withHeaders([
            'x-api-key' => $apiKey,
            'anthropic-version' => '2023-06-01',
            'content-type' => 'application/json',
        ])->timeout(120)->post(
            rtrim(config('nplusone-autofix.anthropic.base_url'), '/').'/v1/messages',
            [
                'model' => $model,
                'max_tokens' => config('nplusone-autofix.anthropic.max_tokens'),
                'system' => $system,
                'messages' => [
                    ['role' => 'user', 'content' => $user],
                ],
            ]
        );

        if (! $response->successful()) {
            $this->error('  Anthropic API error: '.$response->status().' '.Str::limit($response->body(), 200));

            return null;
        }

        $body = $response->json();
        $text = $body['content'][0]['text'] ?? '';
        $text = trim($text);
        // Tolerate a single fenced block even though we asked for raw JSON.
        if (str_starts_with($text, '```')) {
            $text = trim(preg_replace('/^```(?:json)?\s*|\s*```$/m', '', $text));
        }

        $decoded = json_decode($text, true);
        if (! is_array($decoded)) {
            $this->error('  Claude response was not JSON. Raw: '.Str::limit($text, 200));

            return null;
        }
        if (! empty($decoded['abort'])) {
            $this->warn('  Claude declined to fix this one.');

            return null;
        }
        foreach (['file', 'search', 'replace'] as $required) {
            if (! array_key_exists($required, $decoded) || ! is_string($decoded[$required])) {
                $this->error("  Claude response missing key: $required");

                return null;
            }
        }

        return $decoded;
    }

    private function indent(string $s): string
    {
        return preg_replace('/^/m', '    ', $s);
    }
}
