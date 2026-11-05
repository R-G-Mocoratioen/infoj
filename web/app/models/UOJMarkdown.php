<?php

class UOJMarkdown {
    public static function render(string $markdown, bool $slide = false): string {
        return self::renderMany([$markdown], $slide)[0];
    }

    public static function renderMany(array $documents, bool $slide = false): array {
        if (!$documents) {
            return [];
        }
        $size = 0;
        foreach ($documents as $document) {
            if (!is_string($document)) {
                throw new InvalidArgumentException('Markdown documents must be strings');
            }
            $size += strlen($document);
        }
        if ($size > 1000000) {
            throw new InvalidArgumentException('Markdown content is too long');
        }
        $request = json_encode(['documents' => array_values($documents), 'slide' => $slide],
                               JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $input = tmpfile();
        if ($input === false) {
            throw new RuntimeException('Cannot prepare Markdown renderer input');
        }
        try {
            if (fwrite($input, $request) !== strlen($request) || !rewind($input)) {
                throw new RuntimeException('Cannot write Markdown renderer input');
            }
            // No shell or user content in command arguments; the original parser reads JSON from stdin.
            $process = proc_open(['/usr/bin/node', '--max-old-space-size=128', __DIR__ . '/uoj-markdown.js'],
                                 [0 => $input, 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes,
                                 null, ['LANG' => 'C.UTF-8', 'PATH' => '/usr/bin:/bin']);
        } finally {
            fclose($input);
        }
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start Markdown renderer');
        }

        $output = ['', ''];
        $deadline = microtime(true) + 10;
        try {
            foreach ($pipes as $pipe) {
                stream_set_blocking($pipe, false);
            }
            do {
                foreach ([1, 2] as $fd) {
                    $output[$fd - 1] .= stream_get_contents($pipes[$fd], 65536);
                }
                if (strlen($output[0]) > 16 * 1024 * 1024 || strlen($output[1]) > 8192) {
                    throw new RuntimeException('Markdown renderer output limit exceeded');
                }
                $status = proc_get_status($process);
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('Markdown renderer timed out');
                }
                if ($status['running']) {
                    usleep(10000);
                }
            } while ($status['running'] || !feof($pipes[1]) || !feof($pipes[2]));
        } finally {
            if (proc_get_status($process)['running']) {
                proc_terminate($process, 9);
            }
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            $exitCode = proc_close($process);
        }
        if ($exitCode !== 0 || $output[1] !== '') {
            throw new RuntimeException('Markdown rendering failed');
        }
        $rendered = json_decode($output[0], true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($rendered) || !array_is_list($rendered) || count($rendered) !== count($documents)) {
            throw new RuntimeException('Invalid Markdown renderer response');
        }
        foreach ($rendered as $html) {
            if (!is_string($html)) {
                throw new RuntimeException('Invalid Markdown renderer output');
            }
        }
        // Callers apply HTMLPurifier before storing or displaying the rendered HTML.
        return $rendered;
    }
}
