<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Writes a throwaway PHP source file and returns its path. Each test cleans
 * up after itself in an afterEach hook below.
 */
function makeSourceFile(string $body): string
{
    $path = sys_get_temp_dir().'/nplusone_autofix_'.bin2hex(random_bytes(6)).'.php';
    file_put_contents($path, $body);

    return $path;
}

afterEach(function () {
    foreach (glob(sys_get_temp_dir().'/nplusone_autofix_*.php') as $file) {
        @unlink($file);
    }
});

/**
 * Fake the Anthropic /v1/messages endpoint with a Claude-shaped envelope
 * whose text is the given patch JSON.
 */
function fakeClaudePatch(array $patch): void
{
    Http::fake([
        '*/v1/messages' => Http::response([
            'content' => [['type' => 'text', 'text' => json_encode($patch)]],
        ]),
    ]);
}

it('applies the patch and removes the warning row', function () {
    $file = makeSourceFile("<?php\n\$rows = Detector::all();\nforeach (\$rows as \$r) { echo \$r->company->name; }\n");

    DB::table('nplusone_warnings')->insert([
        'sql' => 'select * from companies where id = ?',
        'location' => $file.':3',
    ]);

    fakeClaudePatch([
        'file' => $file,
        'search' => '$rows = Detector::all();',
        'replace' => '$rows = Detector::with(\'company\')->get();',
        'explanation' => 'Eager-load company to remove the N+1.',
    ]);

    $this->artisan('nplusone:autofix')->assertSuccessful();

    expect(file_get_contents($file))->toContain("with('company')");
    expect(DB::table('nplusone_warnings')->count())->toBe(0);
});

it('does not modify files or delete rows on --dry-run', function () {
    $original = "<?php\n\$rows = Detector::all();\n";
    $file = makeSourceFile($original);

    DB::table('nplusone_warnings')->insert([
        'sql' => 'select * from companies where id = ?',
        'location' => $file.':2',
    ]);

    fakeClaudePatch([
        'file' => $file,
        'search' => '$rows = Detector::all();',
        'replace' => '$rows = Detector::with(\'company\')->get();',
        'explanation' => 'x',
    ]);

    $this->artisan('nplusone:autofix --dry-run')->assertSuccessful();

    expect(file_get_contents($file))->toBe($original);
    expect(DB::table('nplusone_warnings')->count())->toBe(1);
});

it('skips when the search text is not unique', function () {
    $original = "<?php\n\$x = 1;\n\$x = 1;\n";
    $file = makeSourceFile($original);

    DB::table('nplusone_warnings')->insert([
        'sql' => 'select ...',
        'location' => $file.':2',
    ]);

    fakeClaudePatch([
        'file' => $file,
        'search' => '$x = 1;',
        'replace' => '$x = 2;',
        'explanation' => 'x',
    ]);

    $this->artisan('nplusone:autofix')->assertFailed();

    expect(file_get_contents($file))->toBe($original);
    expect(DB::table('nplusone_warnings')->count())->toBe(1);
});

it('fails cleanly when the api key is missing', function () {
    config()->set('nplusone-autofix.anthropic.api_key', null);

    $this->artisan('nplusone:autofix')
        ->expectsOutputToContain('ANTHROPIC_API_KEY is not set')
        ->assertFailed();
});

it('reports success with nothing to do when the table is empty', function () {
    $this->artisan('nplusone:autofix')
        ->expectsOutputToContain('No warnings to fix.')
        ->assertSuccessful();
});
