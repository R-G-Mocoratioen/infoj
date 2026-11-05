<?php
require_once __DIR__ . '/uoj-problem-storage-lib.php';

class UOJProblemConfException extends Exception {
    public function __construct($message) { parent::__construct('<strong>problem.conf</strong>: ' . $message); }
}
class UOJFileNotFoundException extends Exception {
    public function __construct($name) { parent::__construct('file <strong>' . htmlspecialchars($name) . '</strong> not found'); }
}
function dataNewProblem($id) {
    $lock = dataLock($id, true);
    try {
        $directory = dataProblemDir($id);
        if (!is_dir($directory) && !mkdir($directory, 0770)) throw new RuntimeException('cannot create problem data');
        dataSetState($id, false, '请上传数据并验证');
    } finally { dataUnlock($lock); }
}
function dataRemoveContents($directory) {
    foreach (scandir($directory) as $name) {
        if ($name === '.' || $name === '..') continue;
        $path = "$directory/$name";
        if (is_dir($path) && !is_link($path)) { dataRemoveContents($path); rmdir($path); }
        else unlink($path);
    }
}
function dataClearProblemData($problem) {
    $lock = dataLock($problem['id'], true);
    try {
        dataAssertNoActiveJudging($problem['id']);
        $directory = dataProblemDir($problem['id']);
        if (is_dir($directory)) dataRemoveContents($directory);
        else mkdir($directory, 0770);
        dataSetState($problem['id'], false, '数据已清空，请上传并验证');
    } finally { dataUnlock($lock); }
}
function dataRequireFile($id, $name) {
    $path = dataFilePath($id, $name);
    if (!is_file($path)) throw new UOJFileNotFoundException($name);
    return $path;
}
function dataBuildProgram($problem, $name, $sources, $with_header = false, $work_relative = '', $compile_only = false) {
    global $uojMainJudgerWorkPath;
    $directory = dataProblemDir($problem['id']);
    $build = "$directory/.uoj-build";
    if (!is_dir($build)) mkdir($build, 0770);
    $work = $work_relative === '' ? $directory : dataFilePath($problem['id'], $work_relative);
    if (!is_dir($work)) throw new UOJFileNotFoundException($work_relative);
    $temporary = "$build/$name-" . bin2hex(random_bytes(6));
    $result_path = "$temporary.result";
    $error_path = "$temporary.log";
    $trace_path = "$temporary.trace";
    $include = "$uojMainJudgerWorkPath/include";
    $command = ["$uojMainJudgerWorkPath/run/run_program", '--type=compiler', '--tl=15', '--ml=512', '--ol=64',
                '--in=/dev/null', '--out=stderr', '--err=' . $error_path, '--res=' . $result_path,
                '--work-path=' . $work, '--add-readable-raw=' . $directory . '/', '--add-writable-raw=' . $build . '/',
                '--add-readable-raw=' . $include . '/', '/opt/infoj/toolchain/bin/g++', '-std=gnu++17', '-o', $temporary];
    foreach ($sources as $source) $command[] = dataRequireFile($problem['id'], $source);
    if ($work_relative !== '') $command[] = '-I' . $work;
    if ($with_header) $command[] = '-I' . $include;
    if ($compile_only) $command[] = '-c';
    array_push($command, '-lm', '-O2', '-DONLINE_JUDGE');
    $trace = (bool)getenv('INFOJ_TRACE_DATA_COMPILER');
    if ($trace) array_splice($command, 1, 0, ['--show-trace-details']);
    try {
        exec(implode(' ', array_map('escapeshellarg', $command)) . ($trace ? ' 2>' . escapeshellarg($trace_path) : ''), $output, $exit);
        $fields = is_file($result_path) ? preg_split('/\s+/', trim(file_get_contents($result_path))) : [];
        if ($exit !== 0 || count($fields) !== 4 || (int)$fields[0] !== 0 || (int)$fields[3] !== 0 || !is_file($temporary)) {
            $details = is_file($error_path) ? file_get_contents($error_path, false, null, 0, 4000) : 'compiler did not return a result';
            if ($trace && is_file($trace_path)) $details .= file_get_contents($trace_path, false, null, max(0, filesize($trace_path)-4000), 4000);
            throw new RuntimeException(htmlspecialchars($name) . ' compile error (' . implode(',', $fields) . ')<pre>' . htmlspecialchars($details) . '</pre>');
        }
        chmod($temporary, $compile_only ? 0640 : 0750);
        if (!rename($temporary, $compile_only ? "$build/$name.o" : "$directory/$name")) throw new RuntimeException('cannot publish compiled program');
    } finally {
        foreach ([$temporary, $result_path, $error_path, $trace_path] as $path) if (is_file($path)) unlink($path);
    }
}
function dataRunMakefile($problem) {
    global $uojMainJudgerWorkPath;
    $directory = dataProblemDir($problem['id']);
    dataRequireFile($problem['id'], 'Makefile');
    $build = "$directory/.uoj-build";
    if (!is_dir($build)) mkdir($build, 0770);
    // Existing custom Makefiles remain restricted to superusers by the caller.
    $command = ["$uojMainJudgerWorkPath/run/run_program", '--type=compiler', '--unsafe', '--tl=30', '--ml=512',
                '--in=/dev/null', '--out=stderr', '--err=' . "$build/make.log", '--res=' . "$build/make.result",
                '--work-path=' . $directory, '/usr/bin/make', '-B', '-j1', 'CXX=/opt/infoj/toolchain/bin/g++ -std=gnu++17',
                'CC=/opt/infoj/toolchain/bin/gcc -std=gnu17', "INCLUDE_PATH=$uojMainJudgerWorkPath/include"];
    if (PHP_SAPI === 'cli' && getenv('INFOJ_OFFLINE_REBUILD') === '1') $command[] = 'all';
    // Remove the old executable so a successful no-op Makefile cannot reuse it.
    $judger = "$directory/judger";
    if (is_file($judger)) {
        if (is_link($judger) || file_get_contents($judger, false, null, 0, 4) !== "\x7fELF") throw new RuntimeException('custom judger requires manual source/build review');
        unlink($judger);
    }
    $old_path = getenv('PATH'); putenv('PATH=/opt/infoj/toolchain/bin:' . $old_path);
    try { exec(implode(' ', array_map('escapeshellarg', $command)), $output, $exit); }
    finally { putenv('PATH=' . $old_path); }
    $fields = is_file("$build/make.result") ? preg_split('/\s+/', trim(file_get_contents("$build/make.result"))) : [];
    if ($exit !== 0 || count($fields) !== 4 || (int)$fields[0] !== 0 || (int)$fields[3] !== 0) {
        throw new RuntimeException('Makefile failed<pre>' . htmlspecialchars(is_file("$build/make.log") ? file_get_contents("$build/make.log", false, null, 0, 4000) : '') . '</pre>');
    }
    unlink("$build/make.result"); unlink("$build/make.log");
    if (!is_file($judger) || !is_executable($judger) || file_get_contents($judger, false, null, 0, 4) !== "\x7fELF") throw new RuntimeException('Makefile did not rebuild the native judger');
}
class SyncProblemDataHandler {
    private $problem, $user;
    public function __construct($problem, $user) { $this->problem = $problem; $this->user = $user; }
    public function handle() {
        $id = $this->problem['id'];
        $lock = null;
        $state_started = false;
        try {
            $lock = dataLock($id, true);
            $directory = dataProblemDir($id);
            $conf = getUOJConf("$directory/problem.conf");
            if (!is_array($conf)) throw new UOJProblemConfException('配置缺失或格式有误');
            dataSetState($id, false, '正在验证数据及更新程序');
            $state_started = true;
            $requirement = [];
            if (($conf['use_builtin_judger'] ?? null) === 'on') {
                $n = $conf['n_tests'] ?? '10';
                $extra = $conf['n_ex_tests'] ?? '0';
                $sample = $conf['n_sample_tests'] ?? $n;
                if (!validateUInt($n) || (int)$n <= 0 || !validateUInt($extra) || !validateUInt($sample)) throw new UOJProblemConfException('测试点数量无效');
                for ($i = 1; $i <= (int)$n; $i++) {
                    dataRequireFile($id, getUOJProblemInputFileName($conf, $i));
                    $output_name = getUOJProblemOutputFileName($conf, $i);
                    dataRequireFile($id, $output_name);
                    if (($conf['submit_answer'] ?? null) === 'on') $requirement[] = ['name' => "output$i", 'type' => 'text', 'file_name' => $output_name];
                }
                if (($conf['submit_answer'] ?? null) === 'on') {
                    if ($this->problem['hackable']) throw new UOJProblemConfException('提交答案题不能启用 hack');
                } else {
                    if ((int)$sample > (int)$extra) throw new UOJProblemConfException('样例数量不能超过附加测试数量');
                    for ($i = 1; $i <= (int)$extra; $i++) {
                        dataRequireFile($id, getUOJProblemExtraInputFileName($conf, $i));
                        dataRequireFile($id, getUOJProblemExtraOutputFileName($conf, $i));
                    }
                    $requirement[] = ['name' => 'answer', 'type' => 'source code', 'file_name' => 'answer.code'];
                }
                if (($conf['interaction_mode'] ?? null) !== 'on') {
                    if (isset($conf['use_builtin_checker'])) {
                        if (!preg_match('/^[a-zA-Z0-9_]{1,20}$/', $conf['use_builtin_checker'])) throw new UOJProblemConfException('checker 名称无效');
                    } else dataBuildProgram($this->problem, 'chk', ['chk.cpp'], true);
                } else dataBuildProgram($this->problem, 'interactor', ['interactor.cpp'], true);
                if ($this->problem['hackable']) {
                    if (($conf['with_implementer'] ?? null) === 'on') dataBuildProgram($this->problem, 'std', ['require/implementer.cpp', 'std.cpp'], false, 'require');
                    else dataBuildProgram($this->problem, 'std', ['std.cpp']);
                    dataBuildProgram($this->problem, 'val', ['val.cpp'], true);
                }
            } else {
                if (!isSuperUser($this->user)) throw new UOJProblemConfException('自定义 Makefile 需要超级用户权限');
                dataRunMakefile($this->problem);
                $requirement[] = ['name' => 'answer', 'type' => 'source code', 'file_name' => 'answer.code'];
            }
            if (($conf['with_implementer'] ?? null) === 'on') {
                // Includes custom judgers and non-hackable problems. Link afresh
                // with each submitted solution; also compile-check the source here.
                dataBuildProgram($this->problem, 'implementer', ['require/implementer.cpp'], false, 'require', true);
            }
            // Validate public attachments too, but do not build a download archive.
            foreach (dataPublicDownloadEntries($this->problem) as $relative) dataRequireFile($id, $relative);
            $offline = PHP_SAPI === 'cli' && getenv('INFOJ_OFFLINE_REBUILD') === '1';
            if (!$offline && !json_decode($this->problem['submission_requirement'] ?? 'null', true)) {
                $encoded = DB::escape(json_encode($requirement));
                DB::update("update problems set submission_requirement='$encoded' where id=" . (int)$id);
            }
            if (is_file("$directory/download.zip")) unlink("$directory/download.zip");
            dataSetState($id, !$offline, $offline ? '原生程序已重建，等待功能验收' : '数据验证通过');
            return '';
        } catch (Throwable $error) {
            if ($state_started && is_dir(dataProblemDir($id)) && $lock !== null) dataSetState($id, false, '验证失败，请修正数据后重试');
            return $error->getMessage();
        } finally { if ($lock !== null) dataUnlock($lock); }
    }
}
function dataSyncProblemData($problem, $user = null) { return (new SyncProblemDataHandler($problem, $user))->handle(); }
function dataAddExtraTest($problem, $input_file_name, $output_file_name) {
    $id = $problem['id'];
    $lock = dataLock($id, true);
    try {
        $conf = getUOJConf(dataProblemDir($id) . '/problem.conf');
        if (!is_array($conf)) return $conf;
        dataSetState($id, false, '正在添加附加测试');
        $conf['n_ex_tests'] = (int)getUOJConfVal($conf, 'n_ex_tests', 0) + 1;
        $input = dataFilePath($id, getUOJProblemExtraInputFileName($conf, $conf['n_ex_tests']), true);
        $output = dataFilePath($id, getUOJProblemExtraOutputFileName($conf, $conf['n_ex_tests']), true);
        if (!move_uploaded_file($input_file_name, $input) || !move_uploaded_file($output_file_name, $output)) throw new RuntimeException('failed to store hack data');
        chmod($input, 0640); chmod($output, 0640);
        putUOJConf(dataProblemDir($id) . '/problem.conf', $conf);
    } finally { dataUnlock($lock); }
    if (dataSyncProblemData($problem) === '') rejudgeProblemAC($problem);
    else error_log('hack succeeded but data validation failed');
}
