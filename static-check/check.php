<?php
declare(strict_types=1);

function annotation(string $file, string $message, int $line = 1): void
{
    $workspace = realpath(getenv('GITHUB_WORKSPACE') ?: getcwd());
    $absolute = realpath($file) ?: getcwd() . '/' . preg_replace('#^\./#', '', $file);
    $rootParts = explode('/', trim($workspace, '/'));
    $fileParts = explode('/', trim($absolute, '/'));
    while ($rootParts && $fileParts && $rootParts[0] === $fileParts[0]) {
        array_shift($rootParts);
        array_shift($fileParts);
    }
    $relative = str_repeat('../', count($rootParts)) . implode('/', $fileParts);
    $message = str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $message);
    $property = str_replace(['%', "\r", "\n", ':', ','], ['%25', '%0D', '%0A', '%3A', '%2C'], $relative);
    printf("::error file=%s,line=%d::%s\n", $property, $line, $message);
}

function literalString(array $tokens): ?string
{
    if (count($tokens) !== 1 || !is_array($tokens[0]) || $tokens[0][0] !== T_CONSTANT_ENCAPSED_STRING) {
        return null;
    }
    $quoted = $tokens[0][1];
    $value = substr($quoted, 1, -1);
    return $quoted[0] === "'" ? str_replace(["\\\\", "\\'"], ["\\", "'"], $value) : stripcslashes($value);
}

function registrationNames(string $content): array
{
    $tokens = array_values(array_filter(
        token_get_all($content),
        static function ($token): bool {
            return !is_array($token) || !in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true);
        }
    ));
    $text = static function ($token): string {
        return is_array($token) ? $token[1] : ($token ?? '');
    };
    $registrar = 'Magento\\Framework\\Component\\ComponentRegistrar';
    $aliases = ['componentregistrar'];
    foreach ($tokens as $index => $token) {
        if (is_array($token) && $token[0] === T_USE
            && strcasecmp(ltrim($text($tokens[$index + 1] ?? null), '\\'), $registrar) === 0
            && ($tokens[$index + 2][0] ?? null) === T_AS) {
            $aliases[] = strtolower($text($tokens[$index + 3] ?? null));
        }
    }
    $isRegistrar = static function ($token) use ($text, $aliases, $registrar): bool {
        return is_array($token)
            && in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
            && (in_array(strtolower($text($token)), $aliases, true)
                || strcasecmp(ltrim($text($token), '\\'), $registrar) === 0);
    };
    $modules = [];
    $uncertain = false;
    $registrarCalls = 0;
    foreach ($tokens as $index => $token) {
        if ($text($tokens[$index + 1] ?? null) !== '::'
            || strtolower($text($tokens[$index + 2] ?? null)) !== 'register'
            || $text($tokens[$index + 3] ?? null) !== '(') {
            continue;
        }
        if (!$isRegistrar($token)) {
            $uncertain = true;
            continue;
        }
        $registrarCalls++;
        $arguments = [];
        $argument = [];
        $depth = 0;
        for ($position = $index + 4; $position < count($tokens); $position++) {
            $part = $tokens[$position];
            if ($depth === 0 && ($part === ',' || $part === ')')) {
                $arguments[] = $argument;
                $argument = [];
                if ($part === ')') {
                    break;
                }
                continue;
            }
            if (in_array($part, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($part, [')', ']', '}'], true)) {
                $depth--;
            }
            $argument[] = $part;
        }
        $values = [];
        foreach ($arguments as $offset => $argument) {
            $key = ['type', 'componentName', 'path'][$offset] ?? $offset;
            if (($argument[1] ?? null) === ':') {
                $key = $text($argument[0]);
                $argument = array_slice($argument, 2);
            }
            $values[$key] = $argument;
        }
        $typeTokens = $values['type'] ?? [];
        $type = literalString($typeTokens);
        if (count($typeTokens) === 3 && $isRegistrar($typeTokens[0]) && $text($typeTokens[1]) === '::') {
            $constant = $text($typeTokens[2]);
            if (in_array($constant, ['MODULE', 'THEME', 'LIBRARY', 'LANGUAGE', 'SETUP'], true)) {
                $type = strtolower($constant);
            }
        }
        $name = literalString($values['componentName'] ?? []);
        if ($type === null || $name === null) {
            $uncertain = true;
        } elseif ($type === 'module') {
            $modules[] = $name;
        }
    }
    $fallback = [];
    if ($uncertain || $registrarCalls === 0) {
        foreach ($tokens as $token) {
            if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                $fallback[] = literalString([$token]);
            }
        }
    }
    return [$modules, $fallback];
}

function metadata(): int
{
    if (!is_file('composer.json')) {
        throw new RuntimeException('composer.json: missing file');
    }
    $composer = json_decode(file_get_contents('composer.json'), true, 512, JSON_THROW_ON_ERROR);
    $modules = [];
    $registrations = [];
    $fallbackSources = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator('.', FilesystemIterator::SKIP_DOTS),
        static function (SplFileInfo $file): bool {
            return !$file->isLink() && (!$file->isDir() || !in_array($file->getFilename(), ['vendor', 'node_modules', '_ghamagento'], true));
        }
    ));
    foreach ($iterator as $file) {
        $path = $file->getPathname();
        if ($file->getFilename() === 'registration.php') {
            [$names, $fallback] = registrationNames(file_get_contents($path));
            $registrations = array_merge($registrations, $names);
            $fallbackSources = array_merge($fallbackSources, $fallback);
        }
        $parts = explode(DIRECTORY_SEPARATOR, $path);
        if ($file->getFilename() !== 'module.xml' || basename(dirname($path)) !== 'etc'
            || count($parts) - 1 > 5 || in_array('Test', $parts, true)) {
            continue;
        }
        libxml_use_internal_errors(true);
        $xml = simplexml_load_file($path, SimpleXMLElement::class, LIBXML_NONET);
        if ($xml === false || !isset($xml->module['name'])
            || !preg_match('/^[A-Za-z0-9]+_[A-Za-z0-9]+$/', (string) $xml->module['name'])) {
            throw new RuntimeException("$path: invalid module declaration");
        }
        $modules[$path] = (string) $xml->module['name'];
    }
    if (!$modules && ($composer['type'] ?? 'library') === 'magento2-module') {
        annotation('etc/module.xml', 'No etc/module.xml declaring a module was found');
        return 1;
    }
    $failed = 0;
    foreach ($modules as $path => $name) {
        $covered = in_array($name, $registrations, true);
        $covered = $covered || in_array($name, $fallbackSources, true);
        if (!$covered) {
            annotation($path, "Module $name has no matching ComponentRegistrar::MODULE registration in registration.php");
            $failed = 1;
        }
    }
    return $failed;
}

try {
    if (($argv[1] ?? '') === 'metadata') {
        exit(metadata());
    }
    if (($argv[1] ?? '') === 'lint') {
        $failed = 0;
        foreach (array_slice($argv, 2) as $file) {
            try {
                $pipes = [];
                $process = proc_open([PHP_BINARY, '-n', '-l', $file], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
                if (!is_resource($process)) {
                    throw new RuntimeException('could not start PHP lint');
                }
                $output = stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                $status = proc_close($process);
                if ($status === 0) {
                    continue;
                }
                preg_match_all('/ on line (\d+)/', $output, $matches);
                $line = $matches[1] ? (int) end($matches[1]) : 1;
                if ($status !== 255 || !preg_match('/Parse error|syntax error/i', $output)) {
                    annotation($file, "PHP lint check error (exit $status): " . trim($output), $line);
                } else {
                    annotation($file, trim($output), $line);
                }
                $failed = 1;
            } catch (Throwable $error) {
                annotation($file, 'PHP lint check error: ' . $error->getMessage());
                $failed = 1;
            }
        }
        exit($failed);
    }
    throw new RuntimeException('Unknown helper mode');
} catch (Throwable $error) {
    $message = str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $error->getMessage());
    printf("::error::%s\n", $message);
    exit(1);
}
