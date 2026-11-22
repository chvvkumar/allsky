<?php
declare(strict_types=1);

include_once('functions.php');
initialize_variables();
include_once('authenticate.php');
include_once('utilbase.php');

/**
 * IMAGESUTIL
 *
 * AJAX endpoints used by the page that lists a day's images (includes/images.php).
 */
class IMAGESUTIL extends UTILBASE
{
    // What can be regenerated. "all" lets generateForDay.sh decide.
    private const REGENERATE_TYPES = ['timelapse', 'keogram', 'startrails', 'keolapse', 'all'];

    private const NO_SUDO_MESSAGE = 'Missing sudo permission needed to regenerate timelapses, keograms and startrails.'
        . ' Log in to the Pi and run: allsky-config recreate_files Then try again.';

    protected function getRoutes(): array
    {
        return [
            'DeleteImage' => ['post'],
            'RegenerateStart' => ['post'],
            'RegenerateOutput' => ['post'],
            'RegenerateLatest' => ['post'],
            'RegenerateDismiss' => ['post'],
        ];
    }

    /**
     * Check that $day is the name of a directory in ALLSKY_IMAGES and return its real path.
     */
    private function dayDirectory($day): string
    {
        if (!is_valid_directory($day)) {
            $this->send400('Invalid day.');
        }
        $base = realpath(ALLSKY_IMAGES);
        $dir = realpath(ALLSKY_IMAGES . "/$day");
        if ($base === false || $dir === false || !is_dir($dir) ||
            strpos($dir, rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) !== 0) {
            $this->send400('Invalid day.');
        }
        return $dir;
    }

    /**
     * The day a Regenerate request is for.
     * The sudo rule for generateForDay.sh allows any arguments, so only a date is accepted.
     */
    private function regenerateDay(): string
    {
        $day = $_POST['day'] ?? '';
        if (!is_string($day) || preg_match('/^[0-9]{8}$/', $day) !== 1) {
            $this->send400('Invalid day.');
        }
        $this->dayDirectory($day);
        return $day;
    }

    /**
     * Delete one or more images in a day's directory, along with their
     * thumbnails and their rows in the images table of the database.
     *
     * POST fields:
     *   day     The directory in ALLSKY_IMAGES.
     *   images  A JSON array of image names.
     *
     * Every name is checked before anything is deleted.
     * The response says what happened to each image:
     *   deleted  Names whose image is gone.
     *   failed   Names whose image is still there.
     *   dbRows   Number of database rows removed; see deleteDatabaseRows().
     *   message  Any error text from "rm".
     */
    public function postDeleteImage(): void
    {
        global $re_image_name, $re_test_image_name, $test_directory;

        $day = $_POST['day'] ?? '';
        $dir = $this->dayDirectory($day);

        // The names are sent as JSON in one field so a long list is not limited by max_input_vars.
        $images = $_POST['images'] ?? null;
        $images = is_string($images) ? json_decode($images, true) : null;
        if (!is_array($images) || count($images) === 0) {
            $this->send400('No images specified.');
        }

        $re = $this->startsWith($day, $test_directory) ? $re_test_image_name : $re_image_name;
        $paths = [];
        foreach ($images as $image) {
            // The regular expressions allow control characters, which "rm" could not be given.
            if (!is_string($image) || $image !== basename($image) || preg_match($re, $image) !== 1 ||
                preg_match('/[\x00-\x1f\x7f]/', $image) === 1 || strlen($image) > 255) {
                $this->send400('Invalid image name.');
            }
            $paths[] = "$dir/$image";
            $paths[] = "$dir/thumbnails/$image";
        }

        // The images belong to the Allsky owner so, like deleting a whole day, "sudo rm" is needed.
        // Chunks keep each command well under the limit on the length of its arguments.
        $errors = [];
        foreach (array_chunk($paths, 500) as $chunk) {
            $result = $this->runProcess(array_merge(['/usr/bin/sudo', '/bin/rm', '-f', '--'], $chunk));
            if ($result['error']) {
                $errors[] = trim((string)$result['message']);
            }
        }

        // Report what is actually on disk now, whatever "rm" said.
        clearstatcache();
        $deleted = [];
        $failed = [];
        foreach (array_unique($images) as $image) {
            if (file_exists("$dir/$image")) {
                $failed[] = $image;
            } else {
                $deleted[] = $image;
            }
        }

        $response = [
            'deleted' => $deleted,
            'failed' => $failed,
            'dbRows' => $this->deleteDatabaseRows($day, $deleted),
        ];
        if (count($errors) > 0) {
            $response['message'] = implode("\n", array_unique($errors));
        }
        $this->sendResponse($response);
    }

    /**
     * Connect to the Allsky database.
     * Like makePdo() in chartutil.php, except for where the MySQL database name comes from.
     *
     * @return PDO|null  null if the database is disabled or there is no database.
     */
    private function makePdo(): ?PDO
    {
        global $settings_array;

        // getDatabaseConfig() does not look at the "Enable Database" setting.
        if (!toBool(getVariableOrDefault($settings_array, 'enabledatabase', "true"))) {
            return null;
        }

        $secretData = getDatabaseConfig();
        $databaseType = $secretData['databasetype'] ?? '';
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];

        if ($databaseType === 'mysql') {
            // The name of the database is an Allsky setting, not a secret.
            // get_database_config() in allsky_shared.py reads it the same way.
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                $secretData['databasehost'],
                (int)($secretData['databaseport'] ?? 3306),
                getVariableOrDefault($settings_array, 'databasedatabase', '')
            );
            return new PDO($dsn, $secretData['databaseuser'], $secretData['databasepassword'], $options);
        }

        if ($databaseType === 'sqlite' && file_exists(ALLSKY_DATABASE)) {
            // Images are added to the database while Allsky is running, so wait if it is locked.
            $options[PDO::ATTR_TIMEOUT] = 5;
            return new PDO('sqlite:' . ALLSKY_DATABASE, null, null, $options);
        }

        return null;
    }

    /**
     * Remove the rows for the given images from the images table so that
     * nothing that reads the list of images from the database still sees them.
     *
     * @return int|null  The number of rows removed,
     *                   null if the database is disabled or there is no database or
     *                   no images table (none of which is an error),
     *                   -1 if the database could not be updated.
     */
    private function deleteDatabaseRows(string $day, array $images): ?int
    {
        $pdo = null;
        try {
            $pdo = $this->makePdo();
            if ($pdo === null) {
                return null;
            }

            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $sql = "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?";
            } else {
                $sql = 'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?';
            }
            $stmt = $pdo->prepare($sql);
            $stmt->execute([ALLSKY_IMAGES_TABLE]);
            if ($stmt->fetchColumn() === false) {
                return null;
            }

            // AS_CAMERAIMAGE holds the image's file name without a directory.
            $stmt = $pdo->prepare(
                'DELETE FROM ' . ALLSKY_IMAGES_TABLE . ' WHERE AS_DATE_NAME = ? AND AS_CAMERAIMAGE = ?'
            );
            $rows = 0;
            $pdo->beginTransaction();
            foreach ($images as $image) {
                $stmt->execute([$day, $image]);
                $rows += $stmt->rowCount();
            }
            $pdo->commit();
            return $rows;
        } catch (\Throwable $e) {
            if ($pdo !== null && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('IMAGESUTIL: unable to delete rows from the database: ' . $e->getMessage());
            return -1;
        }
    }

    private function runDirectory(): string
    {
        $runDir = sys_get_temp_dir() . '/allsky-regenerate';
        if (!is_dir($runDir)) {
            mkdir($runDir, 0775, true);
        }
        return $runDir;
    }

    private function latestFile(string $day): string
    {
        return $this->runDirectory() . '/latest-' . $day . '.json';
    }

    /**
     * The run id in a request, checked.
     */
    private function regenerateRunId(): string
    {
        $runId = $_POST['runId'] ?? '';
        if (!is_string($runId) || preg_match('/^[a-f0-9]{32}$/', $runId) !== 1) {
            $this->send400('Invalid run.');
        }
        return $runId;
    }

    /**
     * Start generateForDay.sh in the background for a day, followed by
     * the same command with "--upload" if there is somewhere to upload to.
     *
     * POST fields:
     *   day   The directory in ALLSKY_IMAGES; must be a date.
     *   type  One of REGENERATE_TYPES.
     *
     * Only one run at a time is allowed on the Pi, and none while endOfNight.sh is running.
     */
    public function postRegenerateStart(): void
    {
        global $settings_array;

        $day = $this->regenerateDay();

        $type = $_POST['type'] ?? '';
        if (!in_array($type, self::REGENERATE_TYPES, true)) {
            $this->send400('Invalid type.');
        }
        if ($type === 'keolapse' && !keolapseInFlow()) {
            $this->send400('The Keolapse module is not installed and enabled in the Night to Day flow.');
        }

        $script = ALLSKY_SCRIPTS . '/generateForDay.sh';
        $sudo = ['/usr/bin/sudo', '--user=' . ALLSKY_OWNER];

        // "sudo -l command" only says if the command is allowed; it does not run it.
        $result = $this->runProcess(array_merge($sudo, ['-n', '-l', $script]));
        if ($result['error']) {
            $this->send403(self::NO_SUDO_MESSAGE);
        }

        $runDir = $this->runDirectory();
        $busy = 'Timelapses, keograms or startrails are already being created on the Pi. Try again when that is done.';

        // Hold a lock from the check for a running job until the new one is started,
        // so two requests at the same time can not both start one.
        $lock = fopen($runDir . '/lock', 'c');
        if ($lock === false) {
            $this->send500('Unable to start regeneration.');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            $this->sendHTTPResponse($busy, 409);
        }

        // The shell started below has the script's name in its command line so it is found as well,
        // which covers the time between the two passes.
        // Anything else with one of the names in its command line, like an editor, also counts.
        $result = $this->runProcess(['/usr/bin/pgrep', '-f', 'generateForDay\.sh|endOfNight\.sh']);
        if ($result['code'] === 0) {
            $this->sendHTTPResponse($busy, 409);
        }
        if ($result['code'] !== 1) {    // 1 == nothing found
            $this->send500('Unable to check for a running regeneration.');
        }

        $runId = bin2hex(random_bytes(16));
        $logFile = $runDir . '/' . $runId . '.log';
        $statusFile = $runDir . '/' . $runId . '.status';
        file_put_contents($logFile, "Regenerating {$type} for {$day}...\n");

        // "-n": never wait for a password; the job has no terminal.
        $sudo[] = '-n';
        $argv = array_merge($sudo, [$script, '--nice', '10']);
        if ($type !== 'all') {
            // With no type generateForDay.sh creates its default set.
            $argv[] = '--' . $type;
        }
        $argv[] = $day;

        // generateForDay.sh only creates the files; a second pass with --upload copies them
        // to the local/remote Website and server.
        // Like endOfNight.sh, only upload what the settings say to upload.
        // The Keolapse module decides for itself, using its own settings.
        $types = ($type === 'all') ? ['keogram', 'startrails', 'timelapse'] : [$type];
        if ($type === 'all' && keolapseInFlow()) {
            $types[] = 'keolapse';
        }
        $uploadTypes = [];
        foreach ($types as $t) {
            if ($t === 'keolapse' || toBool(getVariableOrDefault($settings_array, $t . 'upload', "false"))) {
                $uploadTypes[] = '--' . $t;
            }
        }
        // "generateForDay.sh --upload" fails when there is nowhere to upload to.
        $haveDestination = false;
        foreach (['uselocalwebsite', 'useremotewebsite', 'useremoteserver'] as $setting) {
            if (toBool(getVariableOrDefault($settings_array, $setting, "false"))) {
                $haveDestination = true;
                break;
            }
        }

        $command = implode(' ', array_map('escapeshellarg', $argv));
        $log = ' >> ' . escapeshellarg($logFile) . ' 2>&1';
        $backgroundCommand = '(' . $command . $log;
        if ($haveDestination && count($uploadTypes) > 0) {
            $uploadArgv = array_merge($sudo, [$script, '--upload'], $uploadTypes, [$day]);
            $uploadCommand = implode(' ', array_map('escapeshellarg', $uploadArgv));
            $backgroundCommand .= ' && echo "===== Uploading" ' . $log
                . ' && ' . $uploadCommand . $log;
        }
        $backgroundCommand .= '; code=$?; printf "%s" "$code" > ' . escapeshellarg($statusFile)
            . ') </dev/null >/dev/null 2>&1 & echo $!';

        $descriptors = [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open(['/bin/sh', '-c', $backgroundCommand], $descriptors, $pipes, null, self::PROCESS_ENV);
        if (!is_resource($process)) {
            $this->sendHTTPResponse('Unable to start regeneration.', 500);
        }
        $pid = trim((string)stream_get_contents($pipes[1]));
        $error = trim((string)stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if ($exitCode !== 0 || $pid === '') {
            $this->sendHTTPResponse($error !== '' ? $error : 'Unable to start regeneration.', 500);
        }

        // Remember the latest run for this day so any page load can pick it up again.
        $record = ['runId' => $runId, 'type' => $type, 'startedAt' => (int)round(microtime(true) * 1000)];
        @unlink($this->latestFile($day));
        file_put_contents($this->latestFile($day), json_encode($record));

        $this->sendResponse(['runId' => $runId, 'offset' => 0, 'type' => $type, 'startedAt' => $record['startedAt']]);
    }

    /** The most recent run for a day, with its current state, or record => null. */
    public function postRegenerateLatest(): void
    {
        $day = $this->regenerateDay();

        $file = $this->latestFile($day);
        $record = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        if (!is_array($record) || !preg_match('/^[a-f0-9]{32}$/', (string)($record['runId'] ?? ''))) {
            $this->sendResponse(['record' => null]);
        }

        $runDir = $this->runDirectory();
        $logFile = $runDir . '/' . $record['runId'] . '.log';
        $statusFile = $runDir . '/' . $record['runId'] . '.status';
        $record['missing'] = !is_file($logFile);
        $record['done'] = $record['missing'] || is_file($statusFile);
        $record['exitCode'] = null;
        $record['finishedAt'] = null;
        if (is_file($statusFile)) {
            $record['exitCode'] = (int)trim((string)file_get_contents($statusFile));
            $mtime = @filemtime($statusFile);
            $record['finishedAt'] = $mtime === false ? null : $mtime * 1000;
        }
        $this->sendResponse(['record' => $record]);
    }

    /** Forget the latest run for a day (the job itself is not touched). */
    public function postRegenerateDismiss(): void
    {
        $day = $this->regenerateDay();
        @unlink($this->latestFile($day));
        $this->sendResponse(['dismissed' => true]);
    }

    /** The output of a run from "offset" on, and whether the run is done. */
    public function postRegenerateOutput(): void
    {
        $this->regenerateDay();
        $runId = $this->regenerateRunId();
        $offset = max(0, (int)($_POST['offset'] ?? 0));

        $runDir = $this->runDirectory();
        $logFile = $runDir . '/' . $runId . '.log';
        $statusFile = $runDir . '/' . $runId . '.status';
        if (!is_file($logFile)) {
            // Log is gone (tmp cleared, reboot): tell the page so it can stop waiting.
            $this->sendResponse(['output' => '', 'offset' => 0, 'done' => false, 'exitCode' => null, 'missing' => true]);
        }

        clearstatcache(true, $logFile);
        $size = filesize($logFile);
        if ($size === false) {
            $size = 0;
        }
        if ($offset > $size) {
            $offset = 0;
        }
        $output = '';
        if ($size > $offset) {
            $handle = fopen($logFile, 'rb');
            if ($handle !== false) {
                fseek($handle, $offset);
                $output = (string)stream_get_contents($handle);
                fclose($handle);
            }
        }

        $done = is_file($statusFile);
        $exitCode = null;
        $finishedAt = null;
        if ($done) {
            $exitCode = (int)trim((string)file_get_contents($statusFile));
            $mtime = @filemtime($statusFile);
            $finishedAt = $mtime === false ? null : $mtime * 1000;
        }

        $this->sendResponse([
            'output' => $output,
            'offset' => $size,
            'done' => $done,
            'exitCode' => $exitCode,
            'finishedAt' => $finishedAt,
            'missing' => false,
        ]);
    }
}

(new IMAGESUTIL())->run();
