<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use Kadupul\Platform\Infrastructure\Legacy\PhpCliCheck;
use Symfony\Component\Filesystem\Filesystem;

beforeEach(function (): void {
    $this->root = sys_get_temp_dir() . '/php cli check-' . bin2hex(random_bytes(6));
    mkdir($this->root . '/install', 0700, true);
});

afterEach(function (): void {
    (new Filesystem())->remove($this->root);
});

test('the report is what the check script printed for the section', function (): void {
    file_put_contents($this->root . '/install/cli_check.php', '<?php echo json_encode(["section" => $argv[1], "arguments" => $argc]);');
    // The root holds a space and the section holds shell syntax; neither reaches a shell.
    expect((new PhpCliCheck($this->root))->report(PHP_BINARY, 'extensions; echo x'))
        ->toBe(['section' => 'extensions; echo x', 'arguments' => 2]);
});

test('a script that prints no JSON object gives no report', function (string $program): void {
    file_put_contents($this->root . '/install/cli_check.php', $program);
    expect((new PhpCliCheck($this->root))->report(PHP_BINARY, 'extensions'))->toBeNull();
})->with(['nothing' => ['<?php'], 'text' => ['<?php echo "Fatal error";'], 'a scalar' => ['<?php echo "1";']]);

test('a binary that does not start gives no report', function (): void {
    expect((new PhpCliCheck($this->root))->report($this->root . '/php', 'extensions'))->toBeNull();
});

test('only an executable named like PHP is accepted', function (string $name, int $mode, bool $accepted): void {
    $path = $this->root . '/' . $name;
    file_put_contents($path, '');
    chmod($path, $mode);
    expect(PhpCliCheck::accepts($path))->toBe($accepted);
})->with([
    'php' => ['php', 0700, true],
    'versioned' => ['php8.4', 0700, true],
    'cgi' => ['php8.4-cgi', 0700, true],
    'windows' => ['PHP.EXE', 0700, true],
    'not executable' => ['php', 0600, false],
    'a shell' => ['bash', 0700, false],
    'a prefix only' => ['phpinfo', 0700, false],
    'a trailing newline' => ["php\n", 0700, false],
]);

test('an empty setting is refused', function (): void {
    expect(PhpCliCheck::accepts(''))->toBeFalse();
});
