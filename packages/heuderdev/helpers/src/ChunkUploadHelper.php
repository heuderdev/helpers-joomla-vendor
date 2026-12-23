<?php

// Bloqueia só o acesso direto pela URL; funciona no Joomla 3 a 6, no Laravel e em PHP puro.
if (!defined('_JEXEC') && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    die('Acesso restrito.');
}

if (!class_exists('PlatformHelper', false)) {
    require_once __DIR__ . '/PlatformHelper.php';
}

/**
 * Processa arquivos enormes em pedaços (bytes ou linhas) sem estourar memória nem tempo de execução.
 *
 * Lê por blocos com callback, retoma de onde parou via checkpoint JSON (resumeLines) e divide arquivos
 * em vários menores (splitFile). Todo caminho fica dentro do diretório base; os métodos de operação devolvem o envelope
 * `array{success: bool, status: string, mensagem: string, data: array, errors: array}` e não lançam
 * (erro vira success = false e é registrado no log). Arquivo: ChunkUploadHelper.php.
 *
 * @see docs/chunk-upload-helper.html
 */
class ChunkHelper
{
    private static $defaultBaseDirectory = null;

    private static $logCategory = 'chunk_helper';

    private static $logDirectory = null;

    private static $directoryPermission = 0755;

    private static $filePermission = 0644;

    private static $defaultReadSize = 8388608;

    private static $minReadSize = 1024;

    private static $maxReadSize = 67108864;

    private static $defaultRowsPerChunk = 1000;

    private static $maxLineLength = 10485760;

    private static $maxChunks = 10000000;

    private static function log($level, $message, array $context = array())
    {
        try {
            $priority = PlatformHelper::LOG_INFO;

            switch (strtolower((string) $level)) {
                case 'debug':
                    $priority = PlatformHelper::LOG_DEBUG;
                    break;

                case 'notice':
                    $priority = PlatformHelper::LOG_NOTICE;
                    break;

                case 'warning':
                    $priority = PlatformHelper::LOG_WARNING;
                    break;

                case 'error':
                    $priority = PlatformHelper::LOG_ERROR;
                    break;

                case 'critical':
                    $priority = PlatformHelper::LOG_CRITICAL;
                    break;
            }

            $contextText = '';

            if (!empty($context)) {
                $json = json_encode(
                    $context,
                    JSON_UNESCAPED_UNICODE |
                        JSON_UNESCAPED_SLASHES
                );

                if ($json !== false) {
                    $contextText = ' | Contexto: ' . $json;
                }
            }

            if (
                self::$logDirectory !== null &&
                self::$logDirectory !== ''
            ) {
                $directory = self::resolveLogDirectory(
                    self::$logDirectory
                );

                PlatformHelper::addLogger(
                    array(
                        'text_file' => self::$logCategory . '.php',
                        'text_file_path' => $directory,
                        'text_entry_format' => '{DATETIME} {PRIORITY} {CATEGORY} {MESSAGE}'
                    ),
                    $priority,
                    array(self::$logCategory)
                );
            }

            PlatformHelper::log(
                self::limitText(
                    (string) $message . $contextText,
                    20000
                ),
                $priority,
                self::$logCategory
            );
        } catch (Throwable $error) {
        }
    }

    private static function result($success, $message, array $data = array(), array $errors = array())
    {
        return array(
            'success' => (bool) $success,
            'status' => $success ? 'sucesso' : 'erro',
            'mensagem' => (string) $message,
            'data' => $data,
            'errors' => $errors
        );
    }

    private static function limitText($value, $limit)
    {
        $value = (string) $value;
        $limit = (int) $limit;

        if (strlen($value) <= $limit) {
            return $value;
        }

        return substr($value, 0, $limit) . '...[truncado]';
    }

    private static function normalizePath($path)
    {
        $path = str_replace('\\', '/', (string) $path);
        $path = preg_replace('#/+#', '/', $path);

        return rtrim($path, '/');
    }

    private static function siteRoot()
    {
        $siteRoot = realpath(PlatformHelper::rootPath());

        if ($siteRoot === false) {
            throw new RuntimeException(
                'Não foi possível localizar a raiz do site.'
            );
        }

        return self::normalizePath($siteRoot);
    }

    private static function pathInsideBase($path, $baseDirectory)
    {
        $path = self::normalizePath($path);

        $baseDirectory = rtrim(
            self::normalizePath($baseDirectory),
            '/'
        );

        return (
            $path === $baseDirectory ||
            strpos($path, $baseDirectory . '/') === 0
        );
    }

    private static function validateRawPath($path)
    {
        $path = trim((string) $path);

        if ($path === '') {
            throw new InvalidArgumentException(
                'Caminho inválido.'
            );
        }

        if (
            strpos($path, "\0") !== false ||
            strpos($path, '../') !== false ||
            strpos($path, '..\\') !== false
        ) {
            throw new RuntimeException(
                'Caminho inválido.'
            );
        }

        return str_replace('\\', '/', $path);
    }

    private static function resolveLogDirectory($directory)
    {
        $directory = self::validateRawPath($directory);
        $siteRoot = self::siteRoot();

        if (strpos($directory, '/') !== 0) {
            $directory = $siteRoot .
                '/' .
                trim($directory, '/');
        }

        $directory = self::normalizePath($directory);

        if (!self::pathInsideBase($directory, $siteRoot)) {
            throw new RuntimeException(
                'Diretório de logs fora de JPATH_SITE.'
            );
        }

        if (!self::folderExists($directory)) {
            if (!self::folderCreate(
                $directory,
                self::$directoryPermission
            )) {
                throw new RuntimeException(
                    'Não foi possível criar o diretório de logs.'
                );
            }
        }

        $realDirectory = realpath($directory);

        if ($realDirectory === false) {
            throw new RuntimeException(
                'Não foi possível validar o diretório de logs.'
            );
        }

        return self::normalizePath($realDirectory);
    }

    private static function resolveBaseDirectory($baseDirectory = null)
    {
        $siteRoot = self::siteRoot();

        if ($baseDirectory === null || trim((string) $baseDirectory) === '') {
            if (self::$defaultBaseDirectory !== null) {
                return self::$defaultBaseDirectory;
            }

            return $siteRoot;
        }

        $baseDirectory = self::validateRawPath($baseDirectory);

        if (strpos($baseDirectory, '/') !== 0) {
            $baseDirectory = $siteRoot .
                '/' .
                trim($baseDirectory, '/');
        }

        $baseDirectory = self::normalizePath($baseDirectory);

        if (!self::pathInsideBase($baseDirectory, $siteRoot)) {
            throw new RuntimeException(
                'O diretório base deve estar dentro de JPATH_SITE.'
            );
        }

        if (!self::folderExists($baseDirectory)) {
            if (!self::folderCreate(
                $baseDirectory,
                self::$directoryPermission
            )) {
                throw new RuntimeException(
                    'Não foi possível criar o diretório base.'
                );
            }
        }

        $realBaseDirectory = realpath($baseDirectory);

        if ($realBaseDirectory === false) {
            throw new RuntimeException(
                'Não foi possível validar o diretório base.'
            );
        }

        $realBaseDirectory = self::normalizePath($realBaseDirectory);

        if (!self::pathInsideBase($realBaseDirectory, $siteRoot)) {
            throw new RuntimeException(
                'Diretório base validado não permitido.'
            );
        }

        return $realBaseDirectory;
    }

    private static function sanitizeRelativePath($path)
    {
        $path = self::validateRawPath($path);
        $path = trim($path, '/');

        if ($path === '') {
            throw new InvalidArgumentException(
                'Caminho relativo inválido.'
            );
        }

        $parts = explode('/', $path);
        $safeParts = array();

        foreach ($parts as $part) {
            $part = trim($part);

            if (
                $part === '' ||
                $part === '.' ||
                $part === '..'
            ) {
                throw new RuntimeException(
                    'Caminho relativo inválido.'
                );
            }

            $safePart = self::fileMakeSafe($part);

            if ($safePart === '') {
                throw new RuntimeException(
                    'Caminho relativo inválido.'
                );
            }

            $safeParts[] = $safePart;
        }

        return implode('/', $safeParts);
    }

    private static function resolveFilePath($path, $baseDirectory = null, $mustExist = true)
    {
        $baseDirectory = self::resolveBaseDirectory(
            $baseDirectory
        );

        $path = self::validateRawPath($path);

        if (strpos($path, '/') === 0) {
            $filePath = self::normalizePath($path);
        } else {
            $filePath = self::normalizePath(
                $baseDirectory .
                    '/' .
                    self::sanitizeRelativePath($path)
            );
        }

        if (!self::pathInsideBase($filePath, $baseDirectory)) {
            throw new RuntimeException(
                'Arquivo fora da base autorizada.'
            );
        }

        if (!$mustExist) {
            $directory = dirname($filePath);

            if (!self::folderExists($directory)) {
                if (!self::folderCreate(
                    $directory,
                    self::$directoryPermission
                )) {
                    throw new RuntimeException(
                        'Não foi possível criar o diretório de destino.'
                    );
                }
            }

            return $filePath;
        }

        if (!self::fileExists($filePath)) {
            throw new RuntimeException(
                'Arquivo não encontrado.'
            );
        }

        $realPath = realpath($filePath);

        if ($realPath === false) {
            throw new RuntimeException(
                'Não foi possível validar o arquivo.'
            );
        }

        $realPath = self::normalizePath($realPath);

        if (!self::pathInsideBase($realPath, $baseDirectory)) {
            throw new RuntimeException(
                'Arquivo validado fora da base autorizada.'
            );
        }

        return $realPath;
    }

    private static function relativePath($filePath, $baseDirectory = null)
    {
        $baseDirectory = self::resolveBaseDirectory(
            $baseDirectory
        );

        $filePath = self::normalizePath($filePath);

        if (!self::pathInsideBase($filePath, $baseDirectory)) {
            throw new RuntimeException(
                'Não foi possível gerar o caminho relativo.'
            );
        }

        return ltrim(
            substr($filePath, strlen($baseDirectory)),
            '/'
        );
    }

    private static function normalizeReadSize($readSize)
    {
        $readSize = (int) $readSize;

        if ($readSize <= 0) {
            $readSize = self::$defaultReadSize;
        }

        if ($readSize < self::$minReadSize) {
            $readSize = self::$minReadSize;
        }

        if ($readSize > self::$maxReadSize) {
            $readSize = self::$maxReadSize;
        }

        return $readSize;
    }

    private static function normalizeRowsPerChunk($rowsPerChunk)
    {
        $rowsPerChunk = (int) $rowsPerChunk;

        if ($rowsPerChunk <= 0) {
            $rowsPerChunk = self::$defaultRowsPerChunk;
        }

        return $rowsPerChunk;
    }

    private static function normalizeOffset($offset)
    {
        if ($offset === null || $offset === '') {
            return 0;
        }

        if (!is_numeric($offset)) {
            throw new InvalidArgumentException(
                'Offset inválido.'
            );
        }

        $offset = (float) $offset;

        if ($offset < 0) {
            throw new InvalidArgumentException(
                'Offset inválido.'
            );
        }

        return $offset;
    }

    private static function getFileSize($filePath)
    {
        $size = filesize($filePath);

        if ($size === false || $size < 0) {
            throw new RuntimeException(
                'Não foi possível identificar o tamanho do arquivo.'
            );
        }

        return (float) $size;
    }

    private static function getFileFingerprint($filePath)
    {
        $size = self::getFileSize($filePath);
        $modified = filemtime($filePath);

        return sha1(
            $filePath .
                '|' .
                $size .
                '|' .
                ($modified !== false ? $modified : 0)
        );
    }

    private static function isValidCallback($callback)
    {
        if (!is_callable($callback)) {
            throw new InvalidArgumentException(
                'É obrigatório informar um callback válido para processar chunks.'
            );
        }

        return true;
    }

    private static function buildProgress($filePath, $offset, $chunkIndex, $startedAt, array $extra = array())
    {
        $size = self::getFileSize($filePath);

        $percentual = $size > 0
            ? round(($offset / $size) * 100, 4)
            : 100;

        if ($percentual > 100) {
            $percentual = 100;
        }

        return array_merge(
            array(
                'file_path' => $filePath,
                'file_size' => $size,
                'offset' => $offset,
                'chunk_index' => $chunkIndex,
                'percentual' => $percentual,
                'started_at' => $startedAt,
                'updated_at' => self::agora()
            ),
            $extra
        );
    }

    private static function saveCheckpoint($checkpointPath, array $checkpoint, $baseDirectory = null)
    {
        $checkpointFile = self::resolveFilePath(
            $checkpointPath,
            $baseDirectory,
            false
        );

        $json = json_encode(
            $checkpoint,
            JSON_PRETTY_PRINT |
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES
        );

        if ($json === false) {
            throw new RuntimeException(
                'Não foi possível gerar o checkpoint em JSON.'
            );
        }

        $temporaryFile = $checkpointFile .
            '.tmp_' .
            bin2hex(
                function_exists('random_bytes')
                    ? random_bytes(8)
                    : openssl_random_pseudo_bytes(8)
            );

        $bytes = file_put_contents(
            $temporaryFile,
            $json,
            LOCK_EX
        );

        if ($bytes === false) {
            throw new RuntimeException(
                'Não foi possível gravar o checkpoint temporário.'
            );
        }

        @chmod(
            $temporaryFile,
            self::$filePermission
        );

        if (self::fileExists($checkpointFile)) {
            self::fileDelete($checkpointFile);
        }

        if (!self::fileMove($temporaryFile, $checkpointFile)) {
            if (self::fileExists($temporaryFile)) {
                self::fileDelete($temporaryFile);
            }

            throw new RuntimeException(
                'Não foi possível publicar o arquivo de checkpoint.'
            );
        }

        @chmod(
            $checkpointFile,
            self::$filePermission
        );

        return $checkpointFile;
    }

    private static function loadCheckpoint($checkpointPath, $baseDirectory = null)
    {
        $checkpointFile = self::resolveFilePath(
            $checkpointPath,
            $baseDirectory,
            true
        );

        $content = file_get_contents($checkpointFile);

        if ($content === false || trim($content) === '') {
            throw new RuntimeException(
                'Não foi possível ler o checkpoint.'
            );
        }

        $checkpoint = json_decode(
            $content,
            true
        );

        if (
            json_last_error() !== JSON_ERROR_NONE ||
            !is_array($checkpoint)
        ) {
            throw new RuntimeException(
                'O checkpoint não contém JSON válido.'
            );
        }

        return $checkpoint;
    }

    private static function normalizeLineEndings($line)
    {
        return rtrim(
            (string) $line,
            "\r\n"
        );
    }

    private static function splitBufferByDelimiter($buffer, $delimiter, $keepDelimiter = false)
    {
        $delimiterLength = strlen($delimiter);

        if ($delimiterLength <= 0) {
            throw new InvalidArgumentException(
                'Delimitador de registro inválido.'
            );
        }

        $parts = array();
        $offset = 0;

        while (true) {
            $position = strpos(
                $buffer,
                $delimiter,
                $offset
            );

            if ($position === false) {
                break;
            }

            $length = $position - $offset;

            if ($keepDelimiter) {
                $length += $delimiterLength;
            }

            $parts[] = substr(
                $buffer,
                $offset,
                $length
            );

            $offset = $position + $delimiterLength;
        }

        $remaining = substr($buffer, $offset);

        return array(
            'parts' => $parts,
            'remaining' => $remaining
        );
    }

    private static function ensureValidReadPosition($handle, $offset, $fileSize)
    {
        if ($offset > $fileSize) {
            throw new RuntimeException(
                'O offset informado é maior que o tamanho do arquivo.'
            );
        }

        if (fseek($handle, (int) $offset, SEEK_SET) !== 0) {
            throw new RuntimeException(
                'Não foi possível posicionar a leitura no offset informado.'
            );
        }

        return true;
    }

    /**
     * Define o diretório base das operações; caminho relativo é resolvido a partir da raiz do site.
     *
     * @param string|null $directory Diretório base, absoluto ou relativo à raiz do site; null/vazio volta ao padrão.
     * @return string Caminho absoluto resolvido.
     * @throws RuntimeException Se o diretório ficar fora da raiz do site ou não puder ser criado.
     * @throws InvalidArgumentException Se o caminho for inválido.
     *
     * @example ChunkHelper::setBaseDirectory(JPATH_SITE . '/administrator/components/com_loja');
     */
    public static function setBaseDirectory($directory)
    {
        self::$defaultBaseDirectory = self::resolveBaseDirectory(
            $directory
        );

        return self::$defaultBaseDirectory;
    }

    /**
     * Diretório base atual (o definido por setBaseDirectory() ou a raiz do site).
     *
     * @return string Caminho absoluto.
     */
    public static function getBaseDirectory()
    {
        return self::resolveBaseDirectory(
            self::$defaultBaseDirectory
        );
    }

    /**
     * Categoria usada nos logs do helper (caracteres fora de letras, números, _ . - viram _).
     *
     * @param string $category Ex.: 'chunk_helper'.
     * @return void
     * @throws InvalidArgumentException Se estiver vazia.
     */
    public static function setLogCategory($category)
    {
        $category = trim((string) $category);

        if ($category === '') {
            throw new InvalidArgumentException(
                'Categoria de log inválida.'
            );
        }

        self::$logCategory = preg_replace(
            '/[^a-zA-Z0-9_.-]/',
            '_',
            $category
        );
    }

    /**
     * Define a pasta onde os logs do helper são gravados.
     *
     * @param string $directory Pasta absoluta ou relativa à raiz do site.
     * @return string Caminho absoluto resolvido.
     * @throws RuntimeException Se o caminho for inválido ou ficar fora da raiz do site.
     */
    public static function setLogDirectory($directory)
    {
        self::$logDirectory = self::resolveLogDirectory(
            $directory
        );

        return self::$logDirectory;
    }

    /**
     * Tamanho padrão, em bytes, de cada leitura (padrão 8 MB). É ajustado entre 1024 e o máximo de setMaxReadSize().
     *
     * @param int $readSize Bytes por leitura; zero ou negativo volta ao padrão atual.
     * @return void
     */
    public static function setDefaultReadSize($readSize)
    {
        self::$defaultReadSize = self::normalizeReadSize(
            $readSize
        );
    }

    /**
     * Teto, em bytes, para o tamanho de cada leitura (padrão 64 MB).
     *
     * @param int $readSize Bytes; mínimo 1024.
     * @return void
     * @throws InvalidArgumentException Se for menor que 1024.
     */
    public static function setMaxReadSize($readSize)
    {
        $readSize = (int) $readSize;

        if ($readSize < self::$minReadSize) {
            throw new InvalidArgumentException(
                'Tamanho máximo de leitura inválido.'
            );
        }

        self::$maxReadSize = $readSize;
    }

    /**
     * Quantidade padrão de linhas por lote em readLines() e resumeLines() (padrão 1000).
     *
     * @param int $rowsPerChunk Linhas por lote; zero ou negativo mantém o padrão atual.
     * @return void
     */
    public static function setDefaultRowsPerChunk($rowsPerChunk)
    {
        self::$defaultRowsPerChunk = self::normalizeRowsPerChunk(
            $rowsPerChunk
        );
    }

    /**
     * Tamanho máximo, em bytes, que uma linha (ou registro) pode ter antes de a leitura falhar.
     *
     * @param int $bytes Bytes; maior que zero.
     * @return void
     * @throws InvalidArgumentException Se for menor ou igual a zero.
     */
    public static function setMaxLineLength($bytes)
    {
        $bytes = (int) $bytes;

        if ($bytes <= 0) {
            throw new InvalidArgumentException(
                'Tamanho máximo de linha inválido.'
            );
        }

        self::$maxLineLength = $bytes;
    }

    /**
     * Dados do arquivo antes de processar, inclusive o fingerprint (para detectar mudança entre retomadas).
     *
     * @param string $path Caminho do arquivo.
     * @param string|null $baseDirectory Diretório base; null usa o padrão.
     * @return array{success: bool, status: string, mensagem: string, data: array{path?: string, relative_path?: string, file_name?: string, size?: int, size_formatted?: string, modified_at?: string|null, fingerprint?: string}, errors: array}
     *
     * @example $r = ChunkHelper::info('importacoes/clientes.csv'); echo $r['data']['size_formatted'];
     */
    public static function info($path, $baseDirectory = null)
    {
        try {
            $filePath = self::resolveFilePath(
                $path,
                $baseDirectory,
                true
            );

            $size = self::getFileSize($filePath);
            $modifiedAt = filemtime($filePath);

            return self::result(
                true,
                'Informações do arquivo carregadas com sucesso.',
                array(
                    'path' => $filePath,
                    'relative_path' => self::relativePath(
                        $filePath,
                        $baseDirectory
                    ),
                    'file_name' => basename($filePath),
                    'size' => $size,
                    'size_formatted' => self::formatBytes($size),
                    'modified_at' => $modifiedAt !== false
                        ? date('Y-m-d H:i:s', $modifiedAt)
                        : null,
                    'fingerprint' => self::getFileFingerprint(
                        $filePath
                    )
                )
            );
        } catch (Throwable $error) {
            self::log(
                'error',
                'Falha ao carregar informações do arquivo.',
                array(
                    'arquivo' => $path,
                    'erro' => $error->getMessage()
                )
            );

            return self::result(
                false,
                'Não foi possível carregar informações do arquivo.'
            );
        }
    }

    /**
     * Lê o arquivo em blocos binários sequenciais e entrega cada bloco ao callback.
     *
     * Callback: function (string $data, array $metadata): mixed. Se devolver um array, 'stop' => true interrompe a leitura
     * e 'next_offset' (int) reposiciona a leitura. Opções: 'read_size' (int, bytes), 'offset' (int, onde começar),
     * 'max_chunks' (int), 'on_progress' (callable(array $metadata): void), 'checkpoint_path' (string, grava o progresso),
     * 'checkpoint_base_directory' (string, padrão $baseDirectory).
     *
     * @param string $path Caminho do arquivo.
     * @param callable(string, array<string, mixed>): mixed $callback Recebe o bloco e os metadados de progresso.
     * @param string|null $baseDirectory Diretório base; null usa o padrão.
     * @param array{read_size?: int, offset?: int, max_chunks?: int, on_progress?: callable, checkpoint_path?: string|null, checkpoint_base_directory?: string|null} $options Opções de leitura.
     * @return array{success: bool, status: string, mensagem: string, data: array{file_path?: string, relative_path?: string, mode?: string, completed?: bool, stopped?: bool, file_size?: int, offset?: int|float, chunk_index?: int, bytes_processed?: int, percentual?: int|float, started_at?: string, finished_at?: string, last_result?: mixed, fingerprint?: string}, errors: array}
     */
    public static function readBytes($path, $callback, $baseDirectory = null, array $options = array())
    {
        $startedAt = self::agora();
        $handle = null;

        try {
            self::isValidCallback($callback);

            $filePath = self::resolveFilePath(
                $path,
                $baseDirectory,
                true
            );

            $readSize = self::normalizeReadSize(
                isset($options['read_size'])
                    ? $options['read_size']
                    : self::$defaultReadSize
            );

            $offset = self::normalizeOffset(
                isset($options['offset'])
                    ? $options['offset']
                    : 0
            );

            $maxChunks = isset($options['max_chunks'])
                ? max(1, (int) $options['max_chunks'])
                : self::$maxChunks;

            $onProgress = isset($options['on_progress'])
                ? $options['on_progress']
                : null;

            $checkpointPath = isset($options['checkpoint_path'])
                ? $options['checkpoint_path']
                : null;

            $checkpointBaseDirectory = isset($options['checkpoint_base_directory'])
                ? $options['checkpoint_base_directory']
                : $baseDirectory;

            $fileSize = self::getFileSize($filePath);

            $handle = fopen($filePath, 'rb');

            if ($handle === false) {
                throw new RuntimeException(
                    'Não foi possível abrir o arquivo para leitura.'
                );
            }

            self::ensureValidReadPosition(
                $handle,
                $offset,
                $fileSize
            );

            $chunkIndex = 0;
            $bytesProcessed = 0;
            $stopped = false;
            $lastResult = null;

            while (!feof($handle)) {
                if ($chunkIndex >= $maxChunks) {
                    throw new RuntimeException(
                        'Quantidade máxima de chunks atingida.'
                    );
                }

                $chunkStartOffset = ftell($handle);

                if ($chunkStartOffset === false) {
                    throw new RuntimeException(
                        'Não foi possível identificar a posição de leitura.'
                    );
                }

                $data = fread($handle, $readSize);

                if ($data === false) {
                    throw new RuntimeException(
                        'Falha ao ler o chunk do arquivo.'
                    );
                }

                if ($data === '') {
                    break;
                }

                $chunkEndOffset = ftell($handle);

                if ($chunkEndOffset === false) {
                    throw new RuntimeException(
                        'Não foi possível identificar o final do chunk.'
                    );
                }

                $chunkIndex++;
                $bytesProcessed += strlen($data);

                $metadata = self::buildProgress(
                    $filePath,
                    $chunkEndOffset,
                    $chunkIndex,
                    $startedAt,
                    array(
                        'chunk_start_offset' => $chunkStartOffset,
                        'chunk_end_offset' => $chunkEndOffset,
                        'chunk_bytes' => strlen($data),
                        'bytes_processed' => $bytesProcessed,
                        'fingerprint' => self::getFileFingerprint(
                            $filePath
                        )
                    )
                );

                $lastResult = call_user_func(
                    $callback,
                    $data,
                    $metadata
                );

                if (is_array($lastResult)) {
                    if (!empty($lastResult['stop'])) {
                        $stopped = true;
                    }

                    if (
                        isset($lastResult['next_offset']) &&
                        is_numeric($lastResult['next_offset'])
                    ) {
                        $nextOffset = self::normalizeOffset(
                            $lastResult['next_offset']
                        );

                        self::ensureValidReadPosition(
                            $handle,
                            $nextOffset,
                            $fileSize
                        );

                        $metadata['offset'] = $nextOffset;
                    }
                }

                if ($checkpointPath !== null) {
                    self::saveCheckpoint(
                        $checkpointPath,
                        array_merge(
                            $metadata,
                            array(
                                'mode' => 'bytes',
                                'checkpoint_version' => 1,
                                'stopped' => $stopped,
                                'last_result' => is_scalar($lastResult)
                                    ? $lastResult
                                    : null
                            )
                        ),
                        $checkpointBaseDirectory
                    );
                }

                if (is_callable($onProgress)) {
                    call_user_func(
                        $onProgress,
                        $metadata
                    );
                }

                if ($stopped) {
                    break;
                }
            }

            $finalOffset = ftell($handle);

            fclose($handle);
            $handle = null;

            $completed = !$stopped && $finalOffset >= $fileSize;

            $result = array(
                'file_path' => $filePath,
                'relative_path' => self::relativePath(
                    $filePath,
                    $baseDirectory
                ),
                'mode' => 'bytes',
                'completed' => $completed,
                'stopped' => $stopped,
                'file_size' => $fileSize,
                'offset' => $finalOffset,
                'chunk_index' => $chunkIndex,
                'bytes_processed' => $bytesProcessed,
                'percentual' => $fileSize > 0
                    ? round(($finalOffset / $fileSize) * 100, 4)
                    : 100,
                'started_at' => $startedAt,
                'finished_at' => self::agora(),
                'last_result' => $lastResult,
                'fingerprint' => self::getFileFingerprint(
                    $filePath
                )
            );

            self::log(
                'info',
                'Leitura binária por chunks concluída.',
                $result
            );

            return self::result(
                true,
                $completed
                    ? 'Leitura por chunks concluída.'
                    : 'Leitura por chunks pausada.',
                $result
            );
        } catch (Throwable $error) {
            if (is_resource($handle)) {
                fclose($handle);
            }

            self::log(
                'error',
                'Falha na leitura binária por chunks.',
                array(
                    'arquivo' => $path,
                    'erro' => $error->getMessage()
                )
            );

            return self::result(
                false,
                'Não foi possível processar o arquivo por chunks.'
            );
        }
    }

    /**
     * Lê um arquivo de texto linha a linha, agrupa em lotes e chama o callback por lote.
     *
     * Callback: function (array $linhas, array $metadata): mixed, onde cada item de $linhas é
     * array{line: int, value: string} (número da linha e texto sem o fim de linha). Se devolver um array com
     * 'stop' => true, a leitura para. Opções: 'read_size' (int), 'rows_per_chunk' (int), 'offset' (int), 'line_number' (int, numeração inicial),
     * 'skip_first_line' (bool, ignora o cabeçalho), 'line_delimiter' (string, padrão "\n"), 'keep_line_delimiter' (bool),
     * 'normalize_line_endings' (bool, padrão true), 'max_line_length' (int), 'max_chunks' (int),
     * 'on_progress' (callable(array): void), 'checkpoint_path' (string), 'checkpoint_base_directory' (string).
     *
     * @param string $path Caminho do arquivo.
     * @param callable(array<int, array{line: int, value: string}>, array<string, mixed>): mixed $callback Recebe o lote de linhas e os metadados.
     * @param string|null $baseDirectory Diretório base; null usa o padrão.
     * @param array{read_size?: int, rows_per_chunk?: int, offset?: int, line_number?: int, skip_first_line?: bool, line_delimiter?: string, keep_line_delimiter?: bool, normalize_line_endings?: bool, max_line_length?: int, max_chunks?: int, on_progress?: callable, checkpoint_path?: string|null, checkpoint_base_directory?: string|null} $options Opções de leitura.
     * @return array{success: bool, status: string, mensagem: string, data: array{file_path?: string, relative_path?: string, mode?: string, completed?: bool, stopped?: bool, file_size?: int, offset?: int|float, line_number?: int, chunk_index?: int, rows_processed?: int, bytes_processed?: int, percentual?: int|float, started_at?: string, finished_at?: string, last_result?: mixed, fingerprint?: string}, errors: array}
     *
     * @example ChunkHelper::readLines('planilha.csv', function (array $linhas, array $status) { foreach ($linhas as $l) { echo $l['value']; } }, null, ['rows_per_chunk' => 500]);
     */
    public static function readLines($path, $callback, $baseDirectory = null, array $options = array())
    {
        $startedAt = self::agora();
        $handle = null;

        try {
            self::isValidCallback($callback);

            $filePath = self::resolveFilePath(
                $path,
                $baseDirectory,
                true
            );

            $readSize = self::normalizeReadSize(
                isset($options['read_size'])
                    ? $options['read_size']
                    : self::$defaultReadSize
            );

            $rowsPerChunk = self::normalizeRowsPerChunk(
                isset($options['rows_per_chunk'])
                    ? $options['rows_per_chunk']
                    : self::$defaultRowsPerChunk
            );

            $offset = self::normalizeOffset(
                isset($options['offset'])
                    ? $options['offset']
                    : 0
            );

            $lineNumber = isset($options['line_number'])
                ? max(0, (int) $options['line_number'])
                : 0;

            $skipFirstLine = !empty($options['skip_first_line']);

            $delimiter = isset($options['line_delimiter'])
                ? (string) $options['line_delimiter']
                : "\n";

            if ($delimiter === '') {
                throw new InvalidArgumentException(
                    'Delimitador de linha inválido.'
                );
            }

            $keepDelimiter = !empty($options['keep_line_delimiter']);

            $normalizeLineEndings = isset($options['normalize_line_endings'])
                ? (bool) $options['normalize_line_endings']
                : true;

            $maxLineLength = isset($options['max_line_length'])
                ? max(1, (int) $options['max_line_length'])
                : self::$maxLineLength;

            $maxChunks = isset($options['max_chunks'])
                ? max(1, (int) $options['max_chunks'])
                : self::$maxChunks;

            $onProgress = isset($options['on_progress'])
                ? $options['on_progress']
                : null;

            $checkpointPath = isset($options['checkpoint_path'])
                ? $options['checkpoint_path']
                : null;

            $checkpointBaseDirectory = isset($options['checkpoint_base_directory'])
                ? $options['checkpoint_base_directory']
                : $baseDirectory;

            $fileSize = self::getFileSize($filePath);

            $handle = fopen($filePath, 'rb');

            if ($handle === false) {
                throw new RuntimeException(
                    'Não foi possível abrir o arquivo para leitura.'
                );
            }

            self::ensureValidReadPosition(
                $handle,
                $offset,
                $fileSize
            );

            $buffer = '';
            $chunk = array();
            $chunkIndex = 0;
            $rowsProcessed = 0;
            $bytesProcessed = 0;
            $stopped = false;
            $lastResult = null;
            $firstLine = true;
            // Posição logo após a última linha lida: é o que vai para o checkpoint
            // (o buffer pode já ter lido linhas que ainda não foram entregues).
            $consumedOffset = $offset;

            while (!feof($handle)) {
                $data = fread($handle, $readSize);

                if ($data === false) {
                    throw new RuntimeException(
                        'Falha ao ler parte do arquivo.'
                    );
                }

                if ($data === '') {
                    break;
                }

                $bytesProcessed += strlen($data);
                $buffer .= $data;

                if (strlen($buffer) > $maxLineLength) {
                    throw new RuntimeException(
                        'Uma linha ou registro excede o limite máximo permitido.'
                    );
                }

                $split = self::splitBufferByDelimiter(
                    $buffer,
                    $delimiter,
                    $keepDelimiter
                );

                $buffer = $split['remaining'];

                foreach ($split['parts'] as $line) {
                    $lineNumber++;
                    $consumedOffset += strlen($line) + ($keepDelimiter ? 0 : strlen($delimiter));

                    if (
                        $normalizeLineEndings &&
                        !$keepDelimiter
                    ) {
                        $line = self::normalizeLineEndings($line);
                    }

                    if ($skipFirstLine && $firstLine) {
                        $firstLine = false;

                        continue;
                    }

                    $firstLine = false;

                    $chunk[] = array(
                        'line' => $lineNumber,
                        'value' => $line
                    );

                    if (count($chunk) < $rowsPerChunk) {
                        continue;
                    }

                    $chunkIndex++;

                    if ($chunkIndex > $maxChunks) {
                        throw new RuntimeException(
                            'Quantidade máxima de chunks atingida.'
                        );
                    }

                    $metadata = self::buildProgress(
                        $filePath,
                        $consumedOffset,
                        $chunkIndex,
                        $startedAt,
                        array(
                            'mode' => 'lines',
                            'line_number' => $lineNumber,
                            'rows_in_chunk' => count($chunk),
                            'rows_processed' => $rowsProcessed + count($chunk),
                            'bytes_processed' => $bytesProcessed,
                            'buffer_bytes' => strlen($buffer),
                            'fingerprint' => self::getFileFingerprint(
                                $filePath
                            )
                        )
                    );

                    $lastResult = call_user_func(
                        $callback,
                        $chunk,
                        $metadata
                    );

                    $rowsProcessed += count($chunk);

                    if (
                        is_array($lastResult) &&
                        !empty($lastResult['stop'])
                    ) {
                        $stopped = true;
                    }

                    if ($checkpointPath !== null) {
                        self::saveCheckpoint(
                            $checkpointPath,
                            array_merge(
                                $metadata,
                                array(
                                    'checkpoint_version' => 1,
                                    'stopped' => $stopped
                                )
                            ),
                            $checkpointBaseDirectory
                        );
                    }

                    if (is_callable($onProgress)) {
                        call_user_func(
                            $onProgress,
                            $metadata
                        );
                    }

                    $chunk = array();

                    if ($stopped) {
                        break 2;
                    }
                }
            }

            if (
                !$stopped &&
                $buffer !== ''
            ) {
                $lineNumber++;

                if (
                    $normalizeLineEndings &&
                    !$keepDelimiter
                ) {
                    $buffer = self::normalizeLineEndings($buffer);
                }

                if (!($skipFirstLine && $firstLine)) {
                    $chunk[] = array(
                        'line' => $lineNumber,
                        'value' => $buffer
                    );
                }
            }

            if (
                !$stopped &&
                !empty($chunk)
            ) {
                $chunkIndex++;

                $finalReadOffset = ftell($handle);

                if ($finalReadOffset === false) {
                    throw new RuntimeException(
                        'Não foi possível identificar o offset final.'
                    );
                }

                $metadata = self::buildProgress(
                    $filePath,
                    $finalReadOffset,
                    $chunkIndex,
                    $startedAt,
                    array(
                        'mode' => 'lines',
                        'line_number' => $lineNumber,
                        'rows_in_chunk' => count($chunk),
                        'rows_processed' => $rowsProcessed + count($chunk),
                        'bytes_processed' => $bytesProcessed,
                        'buffer_bytes' => 0,
                        'fingerprint' => self::getFileFingerprint(
                            $filePath
                        )
                    )
                );

                $lastResult = call_user_func(
                    $callback,
                    $chunk,
                    $metadata
                );

                $rowsProcessed += count($chunk);

                if (
                    is_array($lastResult) &&
                    !empty($lastResult['stop'])
                ) {
                    $stopped = true;
                }

                if ($checkpointPath !== null) {
                    self::saveCheckpoint(
                        $checkpointPath,
                        array_merge(
                            $metadata,
                            array(
                                'checkpoint_version' => 1,
                                'stopped' => $stopped
                            )
                        ),
                        $checkpointBaseDirectory
                    );
                }

                if (is_callable($onProgress)) {
                    call_user_func(
                        $onProgress,
                        $metadata
                    );
                }
            }

            $finalOffset = $stopped ? $consumedOffset : ftell($handle);

            fclose($handle);
            $handle = null;

            $completed = !$stopped && $finalOffset >= $fileSize;

            $result = array(
                'file_path' => $filePath,
                'relative_path' => self::relativePath(
                    $filePath,
                    $baseDirectory
                ),
                'mode' => 'lines',
                'completed' => $completed,
                'stopped' => $stopped,
                'file_size' => $fileSize,
                'offset' => $finalOffset,
                'line_number' => $lineNumber,
                'chunk_index' => $chunkIndex,
                'rows_processed' => $rowsProcessed,
                'bytes_processed' => $bytesProcessed,
                'percentual' => $fileSize > 0
                    ? round(($finalOffset / $fileSize) * 100, 4)
                    : 100,
                'started_at' => $startedAt,
                'finished_at' => self::agora(),
                'last_result' => $lastResult,
                'fingerprint' => self::getFileFingerprint(
                    $filePath
                )
            );

            self::log(
                'info',
                'Leitura de linhas por chunks concluída.',
                $result
            );

            return self::result(
                true,
                $completed
                    ? 'Leitura de linhas concluída.'
                    : 'Leitura de linhas pausada.',
                $result
            );
        } catch (Throwable $error) {
            if (is_resource($handle)) {
                fclose($handle);
            }

            self::log(
                'error',
                'Falha na leitura de linhas por chunks.',
                array(
                    'arquivo' => $path,
                    'erro' => $error->getMessage()
                )
            );

            return self::result(
                false,
                'Não foi possível processar o arquivo por linhas.'
            );
        }
    }

    /**
     * Lê por linhas gravando um checkpoint a cada lote; chamado de novo, retoma de onde parou.
     *
     * Na primeira execução (checkpoint ainda não existe) começa do início e cria o checkpoint. Depois, retoma do offset
     * e da linha gravados; falha se o checkpoint não for do modo 'lines' ou se o arquivo de dados mudou desde então.
     * Mesmas opções e callback de readLines().
     *
     * @param string $path Caminho do arquivo de dados.
     * @param string $checkpointPath Caminho do checkpoint JSON.
     * @param callable(array<int, array{line: int, value: string}>, array<string, mixed>): mixed $callback Mesmo callback de readLines().
     * @param string|null $baseDirectory Diretório base; null usa o padrão.
     * @param array<string, mixed> $options Mesmas opções de readLines(); 'checkpoint_base_directory' define a base do checkpoint.
     * @return array{success: bool, status: string, mensagem: string, data: array<string, mixed>, errors: array} Mesmo retorno de readLines().
     */
    public static function resumeLines($path, $checkpointPath, $callback, $baseDirectory = null, array $options = array())
    {
        try {
            $checkpointBaseDirectory = isset($options['checkpoint_base_directory'])
                ? $options['checkpoint_base_directory']
                : $baseDirectory;

            $checkpointFile = self::resolveFilePath(
                $checkpointPath,
                $checkpointBaseDirectory,
                false
            );

            // Primeira execução: sem checkpoint, lê desde o início e o readLines() cria o arquivo.
            $checkpoint = self::fileExists($checkpointFile)
                ? self::loadCheckpoint($checkpointPath, $checkpointBaseDirectory)
                : array('mode' => 'lines', 'offset' => 0, 'line_number' => 0);

            if (
                !isset($checkpoint['mode']) ||
                $checkpoint['mode'] !== 'lines'
            ) {
                throw new RuntimeException(
                    'Checkpoint incompatível com leitura por linhas.'
                );
            }

            $filePath = self::resolveFilePath(
                $path,
                $baseDirectory,
                true
            );

            $fingerprint = self::getFileFingerprint(
                $filePath
            );

            if (
                isset($checkpoint['fingerprint']) &&
                $checkpoint['fingerprint'] !== $fingerprint
            ) {
                throw new RuntimeException(
                    'O arquivo foi alterado desde a criação do checkpoint.'
                );
            }

            $options['offset'] = isset($checkpoint['offset'])
                ? $checkpoint['offset']
                : 0;

            $options['line_number'] = isset($checkpoint['line_number'])
                ? $checkpoint['line_number']
                : 0;

            $options['checkpoint_path'] = $checkpointPath;
            $options['checkpoint_base_directory'] = $checkpointBaseDirectory;

            return self::readLines(
                $path,
                $callback,
                $baseDirectory,
                $options
            );
        } catch (Throwable $error) {
            self::log(
                'error',
                'Falha ao retomar leitura por checkpoint.',
                array(
                    'arquivo' => $path,
                    'checkpoint' => $checkpointPath,
                    'erro' => $error->getMessage()
                )
            );

            return self::result(
                false,
                'Não foi possível retomar o processamento do arquivo.'
            );
        }
    }

    /**
     * Divide um arquivo grande em vários menores numerados (prefixo_000001.ext) dentro de um diretório.
     *
     * Por padrão corta nas quebras de linha sem passar de 1 GB por arquivo. Opções: 'split_by_lines' (bool, padrão true;
     * false corta por bytes puros), 'max_bytes_per_file' (int, padrão 1073741824), 'line_delimiter' (string, padrão "\n"),
     * 'prefix' (string, padrão 'chunk'), 'extension' (string, padrão a do arquivo de origem ou 'part'),
     * 'read_size' (int), 'destination_base_directory' (string, padrão $baseDirectory).
     *
     * @param string $sourcePath Arquivo de origem.
     * @param string $destinationDirectory Pasta onde os pedaços são gravados (criada se não existir).
     * @param string|null $baseDirectory Diretório base da origem; null usa o padrão.
     * @param array{split_by_lines?: bool, max_bytes_per_file?: int, line_delimiter?: string, prefix?: string, extension?: string, read_size?: int, destination_base_directory?: string|null} $options Opções da divisão.
     * @return array{success: bool, status: string, mensagem: string, data: array{source_path?: string, source_size?: int, source_size_formatted?: string, destination_directory?: string, files_count?: int, lines_written?: int, bytes_read?: int, files?: array<int, array{path: string, relative_path: string, file_name: string, bytes: int, lines: int, size_formatted: string}>}, errors: array}
     */
    public static function splitFile($sourcePath, $destinationDirectory, $baseDirectory = null, array $options = array())
    {
        $sourceHandle = null;
        $destinationHandle = null;

        try {
            $sourcePath = self::resolveFilePath(
                $sourcePath,
                $baseDirectory,
                true
            );

            $destinationBaseDirectory = isset($options['destination_base_directory'])
                ? $options['destination_base_directory']
                : $baseDirectory;

            $destinationBaseDirectory = self::resolveBaseDirectory(
                $destinationBaseDirectory
            );

            $destinationDirectory = trim((string) $destinationDirectory);

            if ($destinationDirectory === '') {
                throw new InvalidArgumentException(
                    'Diretório de destino inválido.'
                );
            }

            $destinationPath = self::resolveFilePath(
                rtrim($destinationDirectory, '/') .
                    '/.chunk_helper_directory_probe',
                $destinationBaseDirectory,
                false
            );

            $destinationDirectoryPath = dirname($destinationPath);

            if (self::fileExists($destinationPath)) {
                self::fileDelete($destinationPath);
            }

            $readSize = self::normalizeReadSize(
                isset($options['read_size'])
                    ? $options['read_size']
                    : self::$defaultReadSize
            );

            $maxBytesPerFile = isset($options['max_bytes_per_file'])
                ? max(1, (int) $options['max_bytes_per_file'])
                : 1073741824;

            $splitByLines = isset($options['split_by_lines'])
                ? (bool) $options['split_by_lines']
                : true;

            $lineDelimiter = isset($options['line_delimiter'])
                ? (string) $options['line_delimiter']
                : "\n";

            if ($lineDelimiter === '') {
                throw new InvalidArgumentException(
                    'Delimitador de linha inválido.'
                );
            }

            $prefix = isset($options['prefix'])
                ? preg_replace(
                    '/[^a-zA-Z0-9_-]/',
                    '',
                    (string) $options['prefix']
                )
                : 'chunk';

            if ($prefix === '') {
                $prefix = 'chunk';
            }

            $extension = isset($options['extension'])
                ? trim(
                    ltrim((string) $options['extension'], '.')
                )
                : strtolower(
                    self::fileGetExt(
                        basename($sourcePath)
                    )
                );

            if ($extension === '') {
                $extension = 'part';
            }

            $sourceHandle = fopen($sourcePath, 'rb');

            if ($sourceHandle === false) {
                throw new RuntimeException(
                    'Não foi possível abrir o arquivo de origem.'
                );
            }

            $sourceSize = self::getFileSize($sourcePath);
            $buffer = '';
            $files = array();
            $fileIndex = 0;
            $currentBytes = 0;
            $bytesRead = 0;
            $linesWritten = 0;

            $openDestination = function () use (
                &$destinationHandle,
                &$fileIndex,
                &$currentBytes,
                &$files,
                $destinationDirectoryPath,
                $prefix,
                $extension,
                $destinationBaseDirectory
            ) {
                if (is_resource($destinationHandle)) {
                    fclose($destinationHandle);
                }

                $fileIndex++;

                $fileName = $prefix .
                    '_' .
                    str_pad($fileIndex, 6, '0', STR_PAD_LEFT) .
                    '.' .
                    $extension;

                $filePath = self::resolveFilePath(
                    self::relativePath(
                        $destinationDirectoryPath,
                        $destinationBaseDirectory
                    ) .
                        '/' .
                        $fileName,
                    $destinationBaseDirectory,
                    false
                );

                $destinationHandle = fopen($filePath, 'wb');

                if ($destinationHandle === false) {
                    throw new RuntimeException(
                        'Não foi possível criar arquivo de chunk.'
                    );
                }

                $currentBytes = 0;

                $files[] = array(
                    'path' => $filePath,
                    'relative_path' => self::relativePath(
                        $filePath,
                        $destinationBaseDirectory
                    ),
                    'file_name' => $fileName,
                    'bytes' => 0,
                    'lines' => 0
                );
            };

            $openDestination();

            while (!feof($sourceHandle)) {
                $data = fread($sourceHandle, $readSize);

                if ($data === false) {
                    throw new RuntimeException(
                        'Falha ao ler o arquivo de origem.'
                    );
                }

                if ($data === '') {
                    break;
                }

                $bytesRead += strlen($data);

                if (!$splitByLines) {
                    $offset = 0;
                    $length = strlen($data);

                    while ($offset < $length) {
                        $remainingInFile = $maxBytesPerFile - $currentBytes;

                        if ($remainingInFile <= 0) {
                            $openDestination();
                            $remainingInFile = $maxBytesPerFile;
                        }

                        $lengthToWrite = min(
                            $remainingInFile,
                            $length - $offset
                        );

                        $piece = substr(
                            $data,
                            $offset,
                            $lengthToWrite
                        );

                        $written = fwrite(
                            $destinationHandle,
                            $piece
                        );

                        if ($written === false) {
                            throw new RuntimeException(
                                'Não foi possível gravar o chunk.'
                            );
                        }

                        $currentBytes += $written;
                        $files[count($files) - 1]['bytes'] += $written;
                        $offset += $written;
                    }

                    continue;
                }

                $buffer .= $data;

                if (strlen($buffer) > self::$maxLineLength) {
                    throw new RuntimeException(
                        'Uma linha excede o tamanho máximo permitido durante a divisão.'
                    );
                }

                $split = self::splitBufferByDelimiter(
                    $buffer,
                    $lineDelimiter,
                    true
                );

                $buffer = $split['remaining'];

                foreach ($split['parts'] as $line) {
                    $lineLength = strlen($line);

                    if (
                        $currentBytes > 0 &&
                        $currentBytes + $lineLength > $maxBytesPerFile
                    ) {
                        $openDestination();
                    }

                    $written = fwrite(
                        $destinationHandle,
                        $line
                    );

                    if ($written === false) {
                        throw new RuntimeException(
                            'Não foi possível gravar linha no chunk.'
                        );
                    }

                    $currentBytes += $written;
                    $files[count($files) - 1]['bytes'] += $written;
                    $files[count($files) - 1]['lines']++;
                    $linesWritten++;
                }
            }

            if ($splitByLines && $buffer !== '') {
                if (
                    $currentBytes > 0 &&
                    $currentBytes + strlen($buffer) > $maxBytesPerFile
                ) {
                    $openDestination();
                }

                $written = fwrite(
                    $destinationHandle,
                    $buffer
                );

                if ($written === false) {
                    throw new RuntimeException(
                        'Não foi possível gravar o último bloco.'
                    );
                }

                $currentBytes += $written;
                $files[count($files) - 1]['bytes'] += $written;
                $files[count($files) - 1]['lines']++;
                $linesWritten++;
            }

            fclose($sourceHandle);
            fclose($destinationHandle);

            $sourceHandle = null;
            $destinationHandle = null;

            foreach ($files as $index => $file) {
                @chmod(
                    $file['path'],
                    self::$filePermission
                );

                $files[$index]['size_formatted'] = self::formatBytes(
                    $file['bytes']
                );
            }

            $result = array(
                'source_path' => $sourcePath,
                'source_size' => $sourceSize,
                'source_size_formatted' => self::formatBytes(
                    $sourceSize
                ),
                'destination_directory' => $destinationDirectoryPath,
                'files_count' => count($files),
                'lines_written' => $linesWritten,
                'bytes_read' => $bytesRead,
                'files' => $files
            );

            self::log(
                'info',
                'Arquivo dividido em chunks.',
                $result
            );

            return self::result(
                true,
                'Arquivo dividido em chunks com sucesso.',
                $result
            );
        } catch (Throwable $error) {
            if (is_resource($sourceHandle)) {
                fclose($sourceHandle);
            }

            if (is_resource($destinationHandle)) {
                fclose($destinationHandle);
            }

            self::log(
                'error',
                'Falha ao dividir arquivo em chunks.',
                array(
                    'arquivo' => $sourcePath,
                    'erro' => $error->getMessage()
                )
            );

            return self::result(
                false,
                'Não foi possível dividir o arquivo em chunks.'
            );
        }
    }

    /**
     * Exclui o arquivo de checkpoint (use quando o processamento terminar).
     *
     * Devolve o envelope (array): confira ['success'].
     *
     * @param string $checkpointPath Caminho do checkpoint.
     * @param string|null $baseDirectory Diretório base; null usa o padrão.
     * @return array{success: bool, status: string, mensagem: string, data: array{path?: string}, errors: array}
     */
    public static function deleteCheckpoint($checkpointPath, $baseDirectory = null)
    {
        try {
            $checkpointFile = self::resolveFilePath(
                $checkpointPath,
                $baseDirectory,
                true
            );

            if (!self::fileDelete($checkpointFile)) {
                throw new RuntimeException(
                    'Não foi possível excluir o checkpoint.'
                );
            }

            return self::result(
                true,
                'Checkpoint excluído com sucesso.',
                array(
                    'path' => $checkpointFile
                )
            );
        } catch (Throwable $error) {
            self::log(
                'error',
                'Falha ao excluir checkpoint.',
                array(
                    'checkpoint' => $checkpointPath,
                    'erro' => $error->getMessage()
                )
            );

            return self::result(
                false,
                'Não foi possível excluir o checkpoint.'
            );
        }
    }


    // Sempre UTC, como o resto dos helpers (DateHelper).
    private static function agora()
    {
        if (class_exists('DateHelper')) {
            return DateHelper::nowSql();
        }

        return PlatformHelper::nowSql();
    }

    private static function folderExists($path)
    {
        return PlatformHelper::folderExists($path);
    }

    private static function folderCreate($path, $permissions = 0755)
    {
        return PlatformHelper::folderCreate($path, $permissions);
    }

    private static function fileExists($path)
    {
        return PlatformHelper::fileExists($path);
    }

    private static function fileDelete($path)
    {
        return PlatformHelper::fileDelete($path);
    }

    private static function fileMove($src, $dest)
    {
        return PlatformHelper::fileMove($src, $dest);
    }

    private static function fileGetExt($path)
    {
        return PlatformHelper::getExt($path);
    }

    private static function fileMakeSafe($name)
    {
        return PlatformHelper::makeSafe($name);
    }

    /**
     * Formata bytes em texto legível (B, KB, MB, GB, TB).
     *
     * @param int|float|string $bytes Tamanho em bytes (negativo vira 0).
     * @param int $precision Casas decimais.
     * @return string Ex.: '1.5 KB'.
     *
     * @example ChunkHelper::formatBytes(1610612736); // '1.5 GB'
     */
    public static function formatBytes($bytes, $precision = 2)
    {
        $bytes = max(0, (float) $bytes);

        $units = array(
            'B',
            'KB',
            'MB',
            'GB',
            'TB'
        );

        $power = $bytes > 0
            ? floor(log($bytes, 1024))
            : 0;

        $power = min(
            $power,
            count($units) - 1
        );

        return round(
            $bytes / pow(1024, $power),
            (int) $precision
        ) .
            ' ' .
            $units[$power];
    }
}
