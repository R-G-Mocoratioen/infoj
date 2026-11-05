<?php
// One canonical directory per problem. Generated archives are never stored here.
function dataRoot() {
    return '/var/uoj_data';
}
function dataProblemDir($id) {
    if (!preg_match('/^[1-9][0-9]*$/', (string)$id)) throw new InvalidArgumentException('invalid problem id');
    $path = dataRoot() . '/' . $id;
    if (is_link($path)) throw new RuntimeException('problem directory cannot be a symbolic link');
    return $path;
}
function dataLock($id, $exclusive = false, $nonblocking = false) {
    dataProblemDir($id);
    $directory = dataRoot() . '/.locks';
    if (!is_dir($directory) && !mkdir($directory, 0770, true)) throw new RuntimeException('cannot create problem locks');
    $path = "$directory/$id.lock";
    $new = !is_file($path);
    $handle = fopen($path, 'c+');
    if ($handle === false) throw new RuntimeException('cannot open problem lock');
    if ($new) chmod($path, 0660);
    if (!flock($handle, ($exclusive ? LOCK_EX : LOCK_SH) | (($exclusive || $nonblocking) ? LOCK_NB : 0))) {
        fclose($handle);
        throw new RuntimeException('题目正在评测或下载，请稍后更新数据');
    }
    return $handle;
}
function dataUnlock($handle) { flock($handle, LOCK_UN); fclose($handle); }
function dataAssertNoActiveJudging($id) {
    $id = (int)$id;
    foreach (['submissions'=>"status in ('Judging','Judged, Judging')", 'custom_test_submissions'=>"status='Judging'", 'hacks'=>'judge_time is not null and success is null'] as $table=>$condition) {
        if (DB::selectFirst("select id from $table where problem_id=$id and ($condition) limit 1")) {
            throw new RuntimeException('题目已有评测任务，请等评测完成后再更新数据');
        }
    }
}
function dataSetState($id, $ready, $message = '') {
    if (!$ready) dataAssertNoActiveJudging($id);
    $directory = dataProblemDir($id);
    if (!is_dir($directory)) throw new RuntimeException('problem data directory is missing');
    $temporary = $directory . '/.uoj-state-' . bin2hex(random_bytes(8));
    $value = json_encode(['ready' => (bool)$ready, 'message' => $message, 'updated_at' => time()], JSON_THROW_ON_ERROR);
    if (file_put_contents($temporary, $value) !== strlen($value)) throw new RuntimeException('cannot save data state');
    chmod($temporary, 0640);
    if (!rename($temporary, "$directory/.uoj-state.json")) throw new RuntimeException('cannot publish data state');
    touch($directory);
}
function dataIsReady($id) {
    $directory = dataProblemDir($id);
    if (!is_file("$directory/problem.conf")) return false;
    if (!is_file("$directory/.uoj-state.json")) return true; // Existing published data, before migration.
    $state = json_decode(file_get_contents("$directory/.uoj-state.json"), true);
    return is_array($state) && ($state['ready'] ?? false) === true;
}
function dataSafeRelativeName($name) {
    $name = str_replace('\\', '/', $name);
    if ($name === '' || str_contains($name, "\0") || $name[0] === '/' || preg_match('/^[A-Za-z]:/', $name)) {
        throw new RuntimeException('invalid data file name');
    }
    foreach (explode('/', rtrim($name, '/')) as $part) {
        if ($part === '' || $part === '.' || $part === '..' || str_starts_with($part, '.uoj-') || str_starts_with($part, '.migration')) {
            throw new RuntimeException('invalid data file name');
        }
    }
    if ($name === 'download.zip') throw new RuntimeException('download.zip 是保留的旧缓存名称，请删除后再上传');
    return rtrim($name, '/');
}
function dataFilePath($id, $relative, $create_parents = false) {
    $relative = dataSafeRelativeName($relative);
    $root = dataProblemDir($id);
    $parts = explode('/', $relative);
    $current = $root;
    foreach ($parts as $position => $part) {
        $current .= '/' . $part;
        if (is_link($current)) throw new RuntimeException('data symbolic links are not supported');
        if ($position < count($parts) - 1 && !is_dir($current)) {
            if (file_exists($current)) throw new RuntimeException('data path is not a directory');
            if ($create_parents && !mkdir($current, 0770)) throw new RuntimeException('data directory is missing');
        }
    }
    return $current;
}
function dataAtomicText($id, $relative, $contents) {
    $destination = dataFilePath($id, $relative, true);
    $temporary = dirname($destination) . '/.uoj-write-' . bin2hex(random_bytes(8));
    try {
        if (file_put_contents($temporary, $contents) !== strlen($contents)) throw new RuntimeException('data write failed');
        chmod($temporary, 0640);
        if (!rename($temporary, $destination)) throw new RuntimeException('data replacement failed');
    } finally { if (is_file($temporary)) unlink($temporary); }
}
function dataUploadProblemZip($problem, $filename) {
    $id = $problem['id'];
    $lock = dataLock($id, true);
    $zip = new ZipArchive();
    $opened = false;
    try {
        if ($zip->open($filename) !== true) throw new RuntimeException('不是有效的 ZIP 文件');
        $opened = true;
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->statIndex($i);
            $name = $entry['name'];
            dataSafeRelativeName($name);
            $system = $attributes = 0;
            $zip->getExternalAttributesIndex($i, $system, $attributes);
            if ($system === ZipArchive::OPSYS_UNIX && (($attributes >> 16) & 0170000) === 0120000) {
                throw new RuntimeException('ZIP 中不能包含符号链接');
            }
            if (!str_ends_with($name, '/')) $entries[] = $entry;
        }
        if (!$entries) throw new RuntimeException('ZIP 中没有数据文件');
        $prefix = '';
        $first_parts = array_unique(array_map(fn($entry) => explode('/', str_replace('\\', '/', $entry['name']))[0], $entries));
        if (count($first_parts) === 1 && !array_filter($entries, fn($entry) => !str_contains(str_replace('\\', '/', $entry['name']), '/'))) {
            $prefix = reset($first_parts) . '/';
        }
        $seen = [];
        foreach ($entries as &$entry) {
            $entry['relative'] = dataSafeRelativeName(substr(str_replace('\\', '/', $entry['name']), strlen($prefix)));
            if (isset($seen[$entry['relative']])) throw new RuntimeException('ZIP 中有重名文件');
            $seen[$entry['relative']] = true;
            dataFilePath($id, $entry['relative'], false); // Reject existing symlink components before modifying any file.
        }
        unset($entry);
        if (!is_dir(dataProblemDir($id)) && !mkdir(dataProblemDir($id), 0770)) throw new RuntimeException('无法创建数据目录');
        dataSetState($id, false, '数据已修改，验证并更新程序后才能评测');
        foreach ($entries as $entry) {
            $destination = dataFilePath($id, $entry['relative'], true);
            $temporary = dirname($destination) . '/.uoj-upload-' . bin2hex(random_bytes(8));
            $stream = $zip->getStream($entry['name']);
            if ($stream === false) throw new RuntimeException('无法读取 ZIP 文件');
            $output = fopen($temporary, 'xb');
            $digest = hash_init('crc32b');
            $size = 0;
            try {
                while (!feof($stream)) {
                    $block = fread($stream, 1024 * 1024);
                    if ($block === false || fwrite($output, $block) !== strlen($block)) throw new RuntimeException('数据写入失败');
                    hash_update($digest, $block);
                    $size += strlen($block);
                }
                if ($size !== $entry['size'] || hash_final($digest) !== sprintf('%08x', $entry['crc'] & 0xffffffff)) {
                    throw new RuntimeException('ZIP 文件完整性校验失败');
                }
                fclose($output); $output = null;
                chmod($temporary, 0640);
                if (!rename($temporary, $destination)) throw new RuntimeException('无法替换数据文件');
            } finally {
                fclose($stream);
                if (is_resource($output)) fclose($output);
                if (is_file($temporary)) unlink($temporary);
            }
        }
        return count($entries);
    } finally {
        if ($opened) $zip->close();
        dataUnlock($lock);
    }
}
function dataWriteProblemSettings($problem, $values) {
    $checker = $values['use_builtin_checker'] ?? '';
    if (!preg_match('/^[a-zA-Z0-9_]{1,20}$/', $checker)) throw new RuntimeException('比对函数名称无效');
    $conf = ['use_builtin_judger' => 'on'];
    if ($checker !== 'ownchk') $conf['use_builtin_checker'] = $checker;
    foreach (['n_tests', 'time_limit', 'memory_limit', 'n_ex_tests', 'n_sample_tests'] as $key) {
        $value = $values[$key] ?? '';
        if ($value === '' && in_array($key, ['n_ex_tests', 'n_sample_tests'], true)) $value = '0';
        if (!validateUInt($value) || (!in_array($key, ['n_ex_tests', 'n_sample_tests'], true) && (int)$value < 1)) {
            throw new RuntimeException('测试点数量或限制无效');
        }
        $conf[$key] = $value;
    }
    foreach (['input_pre', 'input_suf', 'output_pre', 'output_suf'] as $key) {
        $value = $values[$key] ?? '';
        if ($value === '' || preg_match('/[\s\x00]/', $value)) throw new RuntimeException('文件名前缀或后缀无效');
        dataSafeRelativeName($value);
        $conf[$key] = $value;
    }
    $lock = dataLock($problem['id'], true);
    try {
        $directory = dataProblemDir($problem['id']);
        if (!is_dir($directory)) mkdir($directory, 0770);
        dataSetState($problem['id'], false, '配置已修改，请验证并更新程序');
        $contents = '';
        foreach ($conf as $key => $value) $contents .= "$key $value\n";
        dataAtomicText($problem['id'], 'problem.conf', $contents);
    } finally { dataUnlock($lock); }
}
function dataPublicDownloadEntries($problem) {
    $id = $problem['id'];
    $conf = getUOJConf(dataProblemDir($id) . '/problem.conf');
    if (!is_array($conf)) throw new RuntimeException('题目数据尚未准备好');
    $extra = json_decode($problem['extra_config'] ?? '{}', true) ?? [];
    $files = [];
    $builtin = ($conf['use_builtin_judger'] ?? null) === 'on';
    if ($builtin && ($conf['submit_answer'] ?? null) === 'on') {
        if (!isset($extra['dont_download_input'])) {
            for ($i = 1; $i <= (int)($conf['n_tests'] ?? 10); $i++) {
                $name = getUOJProblemInputFileName($conf, $i); $files[$name] = $name;
            }
        }
    } elseif ($builtin && !isset($extra['dont_download_sample'])) {
        for ($i = 1; $i <= (int)($conf['n_sample_tests'] ?? $conf['n_tests'] ?? 10); $i++) {
            $name = getUOJProblemExtraInputFileName($conf, $i); $files[$name] = $name;
            if (!isset($extra['dont_download_sample_output'])) {
                $name = getUOJProblemExtraOutputFileName($conf, $i); $files[$name] = $name;
            }
        }
    }
    $attachments = dataProblemDir($id) . '/download';
    if (is_dir($attachments)) foreach (scandir($attachments) as $name) {
        if ($name !== '.' && $name !== '..' && is_file("$attachments/$name")) $files[$name] = "download/$name";
    }
    return $files;
}
function dataStreamZip($problem, $kind, $download_name, $prefix = '') {
    $id = $problem['id'];
    $lock = dataLock($id);
    $process = null; $pipes = [];
    try {
        if (!is_dir(dataProblemDir($id)) || ($kind === 'public' && !dataIsReady($id))) throw new RuntimeException('题目数据尚未准备好');
        $payload = ['root' => dataProblemDir($id), 'prefix' => $prefix, 'files' => $kind === 'public' ? (object)dataPublicDownloadEntries($problem) : null];
        $process = proc_open(['/opt/infoj/toolchain/bin/python3', __DIR__ . '/stream_problem_zip.py'],
                            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) throw new RuntimeException('无法开始 ZIP 下载');
        fwrite($pipes[0], json_encode($payload, JSON_THROW_ON_ERROR)); fclose($pipes[0]);
        if (trim(fgets($pipes[2], 1024) ?: '') !== 'READY') throw new RuntimeException('下载文件缺失或路径无效');
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        set_time_limit(0);
        ignore_user_abort(true); // Reach finally and release the child/lock on disconnect.
        ini_set('zlib.output_compression', '0');
        while (ob_get_level()) ob_end_clean();
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $download_name . '"');
        header('Cache-Control: private, no-store');
        header('X-Accel-Buffering: no');
        while (!feof($pipes[1]) && !connection_aborted()) {
            $block = fread($pipes[1], 65536);
            if ($block === false) break;
            echo $block; flush();
        }
        if (connection_aborted()) proc_terminate($process);
        fclose($pipes[1]);
        $error = stream_get_contents($pipes[2], 2048); fclose($pipes[2]);
        $code = proc_close($process); $process = null;
        if ($code !== 0) error_log('Streaming problem ZIP failed: ' . $error);
    } finally {
        if (is_resource($process)) { proc_terminate($process); proc_close($process); }
        foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
        dataUnlock($lock);
    }
    exit;
}
