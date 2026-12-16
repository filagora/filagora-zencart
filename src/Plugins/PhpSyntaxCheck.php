<?php

declare(strict_types=1);

namespace Filagora\ZenCart\Plugins;

use ParseError;
use ZipArchive;

/**
 * Finds the PHP files in a plugin archive that do not parse, without extracting the archive and
 * without running anything from it: each file is read from the ZIP and handed to PHP's parser
 * (`token_get_all` with `TOKEN_PARSE`), which reports a syntax error and executes no code. It is
 * what `php -l` finds, so an archive whose files fail it is refused at upload instead of being
 * published for someone to install.
 *
 * It reads only what a sane plugin holds: a file bigger than `MAX_FILE_BYTES`, or more than
 * `MAX_BYTES` in all, is left unchecked rather than slowing the upload (the security scan reads the
 * whole archive later).
 */
final class PhpSyntaxCheck
{
    /** File extensions PHP reads as code, as the security scan counts them. */
    private const EXTENSIONS = ['php', 'php3', 'php4', 'php5', 'php7', 'phtml', 'phps', 'inc'];

    private const MAX_FILE_BYTES = 2 * 1024 * 1024;

    private const MAX_BYTES = 24 * 1024 * 1024;

    private const MAX_FILES = 3000;

    /**
     * @return list<array{file: string, line: int, message: string}> The files that do not parse, in archive order.
     */
    public function errorsIn(string $absolutePath): array
    {
        if (! class_exists(ZipArchive::class) || ! is_file($absolutePath)) {
            return [];
        }

        // Read-only: closing an archive opened for writing can rewrite or, for an invalid file,
        // delete it.
        $zip = new ZipArchive;

        if ($zip->open($absolutePath, ZipArchive::RDONLY) !== true) {
            return [];
        }

        $errors = [];
        $read = 0;
        $checked = 0;

        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = (string) $zip->getNameIndex($index);

                if (! $this->isPhp($name)) {
                    continue;
                }

                $stat = $zip->statIndex($index);

                if (! is_array($stat) || $stat['size'] > self::MAX_FILE_BYTES || $read + $stat['size'] > self::MAX_BYTES || ++$checked > self::MAX_FILES) {
                    continue;
                }

                $contents = $zip->getFromIndex($index, self::MAX_FILE_BYTES);

                if (! is_string($contents)) {
                    continue;
                }

                $read += strlen($contents);
                $error = $this->parseError($contents);

                if ($error !== null) {
                    $errors[] = ['file' => $name, 'line' => $error[0], 'message' => $error[1]];
                }
            }
        } finally {
            $zip->close();
        }

        return $errors;
    }

    private function isPhp(string $name): bool
    {
        return ! str_ends_with($name, '/') && in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::EXTENSIONS, true);
    }

    /**
     * @return array{0: int, 1: string}|null
     */
    private function parseError(string $code): ?array
    {
        try {
            // Only the parse matters: it throws on a syntax error, and the tokens are dropped.
            $tokens = token_get_all($code, TOKEN_PARSE);
        } catch (ParseError $error) {
            return [$error->getLine(), $error->getMessage()];
        }

        return null;
    }
}
