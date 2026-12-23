<?php

// Bloqueia só o acesso direto pela URL; funciona no Joomla 3 a 6, no Laravel e em PHP puro.
if (!defined('_JEXEC') && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    die('Acesso restrito.');
}

if (!class_exists('PlatformHelper', false)) {
    require_once __DIR__ . '/PlatformHelper.php';
}

/**
 * Leitura, gravação, cópia, listagem, ZIP e download de arquivos com sandbox contra Directory Traversal.
 *
 * Todo caminho precisa ficar dentro do diretório base (padrão: raiz do site). Os métodos de operação devolvem
 * o array padrão `array{success: bool, status: string, mensagem: string, data: array, errors: array}` e,
 * com setThrowExceptions(true), lançam a exceção em vez de devolver success = false. Funciona no Joomla 3 a 6, Laravel e PHP puro.
 *
 * @see docs/file-helper.html
 */
class FileHelper
{
    private static $defaultBaseDirectory = null;

    private static $directoryPermission = 0755;

    private static $filePermission = 0644;

    private static $throwExceptions = false;

    private static $logCategory = 'file_helper';

    private static $maxReadSize = 52428800;

    private static function log($method, Throwable $error, array $context = array())
    {
        try {
            if (class_exists('LogHelper')) {
                LogHelper::error(
                    '[' . $method . '] ' . $error->getMessage(),
                    self::$logCategory,
                    array_merge(
                        $context,
                        array(
                            'file' => $error->getFile(),
                            'line' => $error->getLine()
                        )
                    )
                );

                return;
            }

            PlatformHelper::log(
                '[' . $method . '] ' .
                    $error->getMessage() .
                    ' | Arquivo: ' . $error->getFile() .
                    ' | Linha: ' . $error->getLine(),
                PlatformHelper::LOG_ERROR,
                self::$logCategory
            );
        } catch (Throwable $logError) {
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

    private static function fail($method, Throwable $error, $message, array $context = array())
    {
        self::log($method, $error, $context);

        if (self::$throwExceptions) {
            throw $error;
        }

        return self::result(
            false,
            $message
        );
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

        if (!PlatformHelper::folderExists($baseDirectory)) {
            if (!PlatformHelper::folderCreate(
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
                'O diretório base validado não é permitido.'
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

            $safePart = PlatformHelper::makeSafe($part);

            if ($safePart === '') {
                throw new RuntimeException(
                    'Caminho relativo inválido.'
                );
            }

            $safeParts[] = $safePart;
        }

        return implode('/', $safeParts);
    }

    private static function sanitizeDirectoryRelativePath($directory)
    {
        $directory = self::validateRawPath($directory);
        $directory = trim($directory, '/');

        if ($directory === '') {
            throw new InvalidArgumentException(
                'Diretório relativo inválido.'
            );
        }

        $parts = explode('/', $directory);
        $safeParts = array();

        foreach ($parts as $part) {
            $part = trim($part);

            if (
                $part === '' ||
                $part === '.' ||
                $part === '..'
            ) {
                throw new RuntimeException(
                    'Diretório relativo inválido.'
                );
            }

            $safePart = PlatformHelper::folderMakeSafe($part);

            if ($safePart === '') {
                throw new RuntimeException(
                    'Diretório relativo inválido.'
                );
            }

            $safeParts[] = $safePart;
        }

        return implode('/', $safeParts);
    }

    private static function resolveDirectory($directory, $baseDirectory = null, $create = true)
    {
        $baseDirectory = self::resolveBaseDirectory(
            $baseDirectory
        );

        $directory = trim((string) $directory);

        if ($directory === '') {
            return $baseDirectory;
        }

        $directory = str_replace('\\', '/', $directory);

        if (strpos($directory, '/') === 0) {
            $directory = self::normalizePath($directory);
        } else {
            $directory = self::normalizePath(
                $baseDirectory .
                    '/' .
                    self::sanitizeDirectoryRelativePath($directory)
            );
        }

        if (!self::pathInsideBase($directory, $baseDirectory)) {
            throw new RuntimeException(
                'Diretório fora da base autorizada.'
            );
        }

        if (!PlatformHelper::folderExists($directory)) {
            if (!$create) {
                throw new RuntimeException(
                    'Diretório não encontrado.'
                );
            }

            if (!PlatformHelper::folderCreate(
                $directory,
                self::$directoryPermission
            )) {
                throw new RuntimeException(
                    'Não foi possível criar o diretório.'
                );
            }
        }

        $realDirectory = realpath($directory);

        if ($realDirectory === false) {
            throw new RuntimeException(
                'Não foi possível validar o diretório.'
            );
        }

        $realDirectory = self::normalizePath($realDirectory);

        if (!self::pathInsideBase($realDirectory, $baseDirectory)) {
            throw new RuntimeException(
                'Diretório validado fora da base autorizada.'
            );
        }

        return $realDirectory;
    }

    private static function resolveFilePath($path, $baseDirectory = null, $mustExist = false)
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

        if ($mustExist) {
            if (!PlatformHelper::fileExists($filePath)) {
                throw new RuntimeException(
                    'Arquivo não encontrado.'
                );
            }

            $realFilePath = realpath($filePath);

            if ($realFilePath === false) {
                throw new RuntimeException(
                    'Não foi possível validar o arquivo.'
                );
            }

            $realFilePath = self::normalizePath($realFilePath);

            if (!self::pathInsideBase($realFilePath, $baseDirectory)) {
                throw new RuntimeException(
                    'Arquivo validado fora da base autorizada.'
                );
            }

            return $realFilePath;
        }

        $directory = dirname($filePath);

        self::resolveDirectory(
            $directory,
            $baseDirectory,
            true
        );

        return $filePath;
    }

    private static function relativePath($absolutePath, $baseDirectory = null)
    {
        $baseDirectory = self::resolveBaseDirectory(
            $baseDirectory
        );

        $absolutePath = self::normalizePath($absolutePath);

        if (!self::pathInsideBase($absolutePath, $baseDirectory)) {
            throw new RuntimeException(
                'Não foi possível gerar caminho relativo.'
            );
        }

        return ltrim(
            substr(
                $absolutePath,
                strlen($baseDirectory)
            ),
            '/'
        );
    }

    private static function siteRelativePath($absolutePath)
    {
        $siteRoot = self::siteRoot();
        $absolutePath = self::normalizePath($absolutePath);

        if (!self::pathInsideBase($absolutePath, $siteRoot)) {
            return null;
        }

        return ltrim(
            substr(
                $absolutePath,
                strlen($siteRoot)
            ),
            '/'
        );
    }

    private static function buildUrl($absolutePath)
    {
        return PlatformHelper::url($absolutePath);
    }

    private static function fileInfo($filePath, $baseDirectory = null)
    {
        $filePath = self::resolveFilePath(
            $filePath,
            $baseDirectory,
            true
        );

        $size = filesize($filePath);

        return array(
            'path' => $filePath,
            'relative_path' => self::relativePath(
                $filePath,
                $baseDirectory
            ),
            'site_relative_path' => self::siteRelativePath(
                $filePath
            ),
            'url' => self::buildUrl($filePath),
            'base_directory' => self::resolveBaseDirectory(
                $baseDirectory
            ),
            'file_name' => basename($filePath),
            'extension' => strtolower(
                PlatformHelper::getExt(basename($filePath))
            ),
            'size' => $size !== false ? (int) $size : 0,
            'modified_at' => date(
                'Y-m-d H:i:s',
                filemtime($filePath)
            ),
            'created_at' => date(
                'Y-m-d H:i:s',
                filectime($filePath)
            )
        );
    }

    private static function fileName($fileName)
    {
        $fileName = basename(
            str_replace('\\', '/', (string) $fileName)
        );

        $fileName = PlatformHelper::makeSafe($fileName);

        if ($fileName === '') {
            throw new InvalidArgumentException(
                'Nome do arquivo inválido.'
            );
        }

        return $fileName;
    }

    private static function randomName($prefix = 'arquivo', $extension = '')
    {
        $prefix = preg_replace(
            '/[^a-zA-Z0-9_-]/',
            '',
            (string) $prefix
        );

        if ($prefix === '') {
            $prefix = 'arquivo';
        }

        if (function_exists('random_bytes')) {
            $random = bin2hex(random_bytes(16));
        } elseif (function_exists('openssl_random_pseudo_bytes')) {
            $bytes = openssl_random_pseudo_bytes(16);

            if ($bytes === false) {
                $random = sha1(
                    uniqid('', true) .
                        mt_rand()
                );
            } else {
                $random = bin2hex($bytes);
            }
        } else {
            $random = sha1(
                uniqid('', true) .
                    mt_rand()
            );
        }

        $extension = trim(
            ltrim((string) $extension, '.')
        );

        return $prefix .
            '_' .
            date('YmdHis') .
            '_' .
            $random .
            ($extension !== '' ? '.' . $extension : '');
    }

    private static function isFileOlderThan($filePath, $timestamp)
    {
        $modifiedAt = filemtime($filePath);

        if ($modifiedAt === false) {
            return false;
        }

        return $modifiedAt < $timestamp;
    }

    /**
     * Define o diretório base (jail) das operações; null/vazio volta para a raiz do site.
     *
     * Caminho relativo é resolvido a partir da raiz do site; o diretório é criado se não existir.
     * @param string|null $directory Diretório base, absoluto ou relativo à raiz do site.
     * @return string Caminho absoluto resolvido.
     * @throws RuntimeException Se o diretório ficar fora da raiz do site ou não puder ser criado.
     * @throws InvalidArgumentException Se o caminho for inválido.
     *
     * @example FileHelper::setBaseDirectory(JPATH_SITE . '/images/uploads');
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
     * Permissão octal usada ao criar pastas (padrão 0755).
     *
     * @param int $permission Ex.: 0755.
     * @return void
     * @throws InvalidArgumentException Se for menor ou igual a zero.
     */
    public static function setDirectoryPermission($permission)
    {
        $permission = (int) $permission;

        if ($permission <= 0) {
            throw new InvalidArgumentException(
                'Permissão de diretório inválida.'
            );
        }

        self::$directoryPermission = $permission;
    }

    /**
     * Permissão octal aplicada aos arquivos gravados, copiados ou movidos (padrão 0644).
     *
     * @param int $permission Ex.: 0644.
     * @return void
     * @throws InvalidArgumentException Se for menor ou igual a zero.
     */
    public static function setFilePermission($permission)
    {
        $permission = (int) $permission;

        if ($permission <= 0) {
            throw new InvalidArgumentException(
                'Permissão de arquivo inválida.'
            );
        }

        self::$filePermission = $permission;
    }

    /**
     * Limite máximo de bytes que read() e readJson() aceitam (padrão 50 MB).
     *
     * @param int $bytes Tamanho em bytes.
     * @return void
     * @throws InvalidArgumentException Se for menor ou igual a zero.
     */
    public static function setMaxReadSize($bytes)
    {
        $bytes = (int) $bytes;

        if ($bytes <= 0) {
            throw new InvalidArgumentException(
                'Tamanho máximo de leitura inválido.'
            );
        }

        self::$maxReadSize = $bytes;
    }

    /**
     * Define se os métodos lançam exceções (true) ou devolvem o array com success = false (padrão).
     *
     * @param bool $throwExceptions true para lançar.
     * @return void
     */
    public static function setThrowExceptions($throwExceptions)
    {
        self::$throwExceptions = (bool) $throwExceptions;
    }

    /**
     * Indica se o arquivo existe dentro do sandbox. Nunca lança: caminho inválido ou fora do jail dá false.
     *
     * @param string $path Caminho do arquivo.
     * @param string|null $baseDirectory Diretório base; null usa o padrão.
     * @return bool
     */
    public static function exists($path, $baseDirectory = null)
    {
        try {
            self::resolveFilePath(
                $path,
                $baseDirectory,
                true
            );

            return true;
        } catch (Throwable $error) {
            return false;
        }
    }

    /**
     * Indica se o diretório existe dentro do sandbox. Nunca lança: caminho inválido ou fora do jail dá false.
     *
     * @param string $directory Caminho do diretório.
     * @param string|null $baseDirectory Diretório base; null usa o padrão.
     * @return bool
     */
    public static function directoryExists($directory, $baseDirectory = null)
    {
        try {
            self::resolveDirectory(
                $directory,
                $baseDirectory,
                false
            );

            return true;
        } catch (Throwable $error) {
            return false;
        }
    }

    /**
     * Garante que o diretório exista, criando-o de forma recursiva com a permissão de diretório configurada.
     *
     * @param string $directory Caminho do diretório.
     * @param string|null $baseDirectory Diretório base; null usa o padrão.
     * @return array{success: bool, status: string, mensagem: string, data: array{path?: string, relative_path?: string}, errors: array}
     * @throws Throwable Só com setThrowExceptions(true).
     */
    public static function ensureDirectory($directory, $baseDirectory = null)
    {
        try {
            $path = self::resolveDirectory(
                $directory,
                $baseDirectory,
                true
            );

            return self::result(
                true,
                'Diretório preparado com sucesso.',
                array(
                    'path' => $path,
                    'relative_path' => self::relativePath(
                        $path,
                        $baseDirectory
                    )
                )
            );
        } catch (Throwable $error) {
            return self::fail(
                __METHOD__,
                $error,
                'Não foi possível preparar o diretório.'
            );
        }
    }

    /**
     * Metadados do arquivo (caminho, URL, extensão, tamanho e datas) em data.
     *
     * @param string $path Caminho do arquivo.
     * @param string|null $baseDirectory Diretório base; null usa o padrão.
     * @return array{success: bool, status: string, mensagem: string, data: array{path?: string, relative_path?: string, site_relative_path?: string|null, url?: string, base_directory?: string, file_name?: string, extension?: string, size?: int, modified_at?: string, created_at?: string}, errors: array}
     * @throws Throwable Só com setThrowExceptions(true).
     *
     * @example $r = FileHelper::info('images/foto.jpg'); $tamanho = $r['data']['size'];
     */
    public static function info($path, $baseDirectory = null)
    {
        try {
            return self::result(
                true,
                'Informações do arquivo carregadas com sucesso.',
                self::fileInfo(
                    $path,
                    $baseDirectory
                )
            );
        } catch (Throwable $error) {
            return self::fail(
                __METHOD__,
                $error,
                'Não foi possível carregar informações do arquivo.'
            );
        }
    }

    /**
     * Lê o conteúdo inteiro do arquivo (em data.content) e seus metadados (em data.file).
     *
     * Falha se o arquivo for maior que o limite ($maxBytes ou setMaxReadSize()).
     *
     * @param string $path Caminho do arquivo.
     * @param string|null $baseDirectory Diretório base; null usa o padrão.
     * @param int|null $maxBytes Limite desta leitura em bytes; null usa o limite global.
     * @return array{success: bool, status: string, mensagem: string, data: array{content?: string, file?: array{path: string, relative_path: string, site_relative_path: string|null, url: string, base_directory: string, file_name: string, extension: string, size: int, modified_at: string, created_at: string}}, errors: array}
     * @throws Throwable Só com setThrowExceptions(true).
     */
    public static function read($path, $baseDirectory = null, $maxBytes = null)
    {
        try {
            $filePath = self::resolveFilePath(
                $path,
                $baseDirectory,
                true
            );

            $size = filesize($filePath);

            if ($size === false) {
                throw new RuntimeException(
                    'Não foi possível identificar o tamanho do arquivo.'
                );
            }

            $maxBytes = $maxBytes === null
                ? self::$maxReadSize
                : (int) $maxBytes;

            if ($maxBytes <= 0) {
                throw new InvalidArgumentException(
                    'Limite de leitura inválido.'
                );
            }

            if ($size > $maxBytes) {
                throw new RuntimeException(
                    'O arquivo excede o limite permitido para leitura.'
                );
            }

            $content = file_get_contents($filePath);

            if ($content === false) {
                throw new RuntimeException(
                    'Não foi possível ler o arquivo.'
                );
            }

            return self::result(
                true,
                'Arquivo lido com sucesso.',
                array(
                    'content' => $content,
                    'file' => self::fileInfo(
                        $filePath,
                        $baseDirectory
                    )
                )
            );
        } catch (Throwable $error) {
            return self::fail(
                __METHOD__,
                $error,
                'Não foi possível ler o arquivo.'
            );
        }
    }

    /**
     * Lê um arquivo JSON e devolve o conteúdo decodificado (array associativo) em data.json.
     *
     * @param string $path Caminho do arquivo.
     * @param string|null $baseDirectory Diretório base; null usa o padrão.
     * @param int|null $maxBytes Limite desta leitura em bytes; null usa o limite global.
     * @return array{success: bool, status: string, mensagem: string, data: array{json?: mixed, file?: array{path: string, relative_path: string, site_relative_path: string|null, url: string, base_directory: string, file_name: string, extension: string, size: int, modified_at: string, created_at: string}}, errors: array}
     * @throws Throwable Só com setThrowExceptions(true).
     *
     * @example $r = FileHelper::readJson('config.json'); if ($r['success']) { $cfg = $r['data']['json']; }
     */
    public static function readJson($path, $baseDirectory = null, $maxBytes = null)
    {
        try {
            $result = self::read(
                $path,
                $baseDirectory,
                $maxBytes
            );

            if (!$result['success']) {
                return $result;
            }

            $data = json_decode(
                $result['data']['content'],
                true
            );

            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new RuntimeException(
                    'O arquivo não contém JSON válido.'
                );
            }

            unset($result['data']['content']);

            $result['data']['json'] = $data;
            $result['mensagem'] = 'Arquivo JSON lido com sucesso.';

            return $result;
        } catch (Throwable $error) {
            return self::fail(
                __METHOD__,
                $error,
                'Não foi possível ler o arquivo JSON.'
            );
        }
    }

    /**
     * Grava conteúdo no arquivo, criando as pastas que faltarem (com lock exclusivo).
     *
     * Valor não escalar é gravado como JSON. Opções: 'overwrite' (bool, padrão true; false falha se o arquivo existir),
     * 'append' (bool, padrão false; true acrescenta ao final).
     *
     * @param string $path Caminho do arquivo de destino.
     * @param mixed $content Texto, escalar, null ou estrutura (vira JSON).
     * @param string|null $baseDirectory Diretório base; null usa o padrão.
     * @param array{overwrite?: bool, append?: bool} $options Opções de gravação.
     * @return array{success: bool, status: string, mensagem: string, data: array{bytes_written?: int, file?: array{path: string, relative_path: string, site_relative_path: string|null, url: string, base_directory: string, file_name: string, extension: string, size: int, modified_at: string, created_at: string}}, errors: array}
     * @throws Throwable Só com setThrowExceptions(true).
     *
     * @example FileHelper::write('storage/app.log', "linha\n", null, ['append' => true]);
     */
    public static function write($path, $content, $baseDirectory = null, array $options = array())
    {
        try {
            $filePath = self::resolveFilePath(
                $path,
                $baseDirectory,
                false
            );

            $append = !empty($options['append']);

            $overwrite = isset($options['overwrite'])
                ? (bool) $options['overwrite']
                : true;

            if (
                PlatformHelper::fileExists($filePath) &&
                !$overwrite &&
                !$append
            ) {
                throw new RuntimeException(
                    'Já existe um arquivo com este nome.'
                );
            }

            $content = is_scalar($content) || $content === null
                ? (string) $content
                : json_encode(
                    $content,
                    JSON_UNESCAPED_UNICODE |
                        JSON_UNESCAPED_SLASHES
                );

            if ($content === false) {
                throw new RuntimeException(
                    'Não foi possível converter o conteúdo para gravação.'
                );
            }

            if ($append) {
                $bytes = file_put_contents(
                    $filePath,
                    $content,
                    FILE_APPEND | LOCK_EX
                );
            } else {
                $bytes = file_put_contents(
                    $filePath,
                    $content,
                    LOCK_EX
                );
            }

            if ($bytes === false) {
                throw new RuntimeException(
                    'Não foi possível gravar o arquivo.'
                );
            }

            @chmod(
                $filePath,
                self::$filePermission
            );

            return self::result(
                true,
                'Arquivo gravado com sucesso.',
                array(
                    'bytes_written' => (int) $bytes,
                    'file' => self::fileInfo(
                        $filePath,
                        $baseDirectory
                    )
                )
            );
        } catch (Throwable $error) {
            return self::fail(
                __METHOD__,
                $error,
                'Não foi possível gravar o arquivo.'
            );
        }
    }

    /**
     * Grava os dados como JSON formatado (pretty print, UTF-8, barras sem escape).
     *
     * @param string $path Caminho do arquivo de destino.
     * @param mixed $data Estrutura a converter em JSON.
     * @param string|null $baseDirectory Diretório base; null usa o padrão.
     * @param array{overwrite?: bool, append?: bool} $options Mesmas opções de write().
     * @return array{success: bool, status: string, mensagem: string, data: array{bytes_written?: int, file?: array{path: string, relative_path: string, site_relative_path: string|null, url: string, base_directory: string, file_name: string, extension: string, size: int, modified_at: string, created_at: string}}, errors: array}
     * @throws Throwable Só com setThrowExceptions(true).
     */
    public static function writeJson($path, $data, $baseDirectory = null, array $options = array())
    {
        try {
            $json = json_encode(
                $data,
                JSON_PRETTY_PRINT |
                    JSON_UNESCAPED_UNICODE |
                    JSON_UNESCAPED_SLASHES
            );

            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new RuntimeException(
                    'Não foi possível converter os dados para JSON.'
                );
            }

            return self::write(
                $path,
                $json,
                $baseDirectory,
                $options
            );
        } catch (Throwable $error) {
            return self::fail(
                __METHOD__,
                $error,
                'Não foi possível gravar o arquivo JSON.'
            );
        }
    }

    /**
     * Acrescenta conteúdo ao final do arquivo (atalho de write() com 'append' => true).
     *
     * @param string $path Caminho do arquivo.
     * @param mixed $content Conteúdo a acrescentar.
     * @param string|null $baseDirectory Diretório base; null usa o padrão.
     * @return array{success: bool, status: string, mensagem: string, data: array{bytes_written?: int, file?: array{path: string, relative_path: string, site_relative_path: string|null, url: string, base_directory: string, file_name: string, extension: string, size: int, modified_at: string, created_at: string}}, errors: array}
     * @throws Throwable Só com setThrowExceptions(true).
     */
    public static function append($path, $content, $baseDirectory = null)
    {
        return self::write(
            $path,
            $content,
            $baseDirectory,
            array(
                'append' => true
            )
        );
    }

    /**
     * Copia um arquivo; origem e destino podem ter diretórios base diferentes.
     *
     * Falha se o destino existir, a menos que $options['overwrite'] seja true.
     *
     * @param string $sourcePath Caminho de origem.
     * @param string $destinationPath Caminho de destino.
     * @param string|null $sourceBaseDirectory Base da origem; null usa o padrão.
     * @param string|null $destinationBaseDirectory Base do destino; null usa o padrão.
     * @param array{overwrite?: bool} $options 'overwrite' (bool, padrão false).
     * @return array{success: bool, status: string, mensagem: string, data: array{source?: array{path: string, relative_path: string, site_relative_path: string|null, url: string, base_directory: string, file_name: string, extension: string, size: int, modified_at: string, created_at: string}, destination?: array{path: string, relative_path: string, site_relative_path: string|null, url: string, base_directory: string, file_name: string, extension: string, size: int, modified_at: string, created_at: string}}, errors: array}
     * @throws Throwable Só com setThrowExceptions(true).
     */
    public static function copy($sourcePath, $destinationPath, $sourceBaseDirectory = null, $destinationBaseDirectory = null, array $options = array())
    {
        try {
            $source = self::resolveFilePath(
                $sourcePath,
                $sourceBaseDirectory,
                true
            );

            $destination = self::resolveFilePath(
                $destinationPath,
                $destinationBaseDirectory,
                false
            );

            $overwrite = !empty($options['overwrite']);

            if (
                PlatformHelper::fileExists($destination) &&
                !$overwrite
            ) {
                throw new RuntimeException(
                    'Já existe um arquivo no destino.'
                );
            }

            if (
                $overwrite &&
                PlatformHelper::fileExists($destination) &&
                !PlatformHelper::fileDelete($destination)
            ) {
                throw new RuntimeException(
                    'Não foi possível substituir o arquivo de destino.'
                );
            }

            if (!PlatformHelper::fileCopy($source, $destination)) {
                throw new RuntimeException(
                    'Não foi possível copiar o arquivo.'
                );
            }

            @chmod(
                $destination,
                self::$filePermission
            );

            return self::result(
                true,
                'Arquivo copiado com sucesso.',
                array(
                    'source' => self::fileInfo(
                        $source,
                        $sourceBaseDirectory
                    ),
                    'destination' => self::fileInfo(
                        $destination,
                        $destinationBaseDirectory
                    )
                )
            );
        } catch (Throwable $error) {
            return self::fail(
                __METHOD__,
                $error,
                'Não foi possível copiar o arquivo.'
            );
        }
    }

    /**
     * Move (ou renomeia) um arquivo; origem e destino podem ter diretórios base diferentes.
     *
     * Falha se o destino existir, a menos que $options['overwrite'] seja true.
     *
     * @param string $sourcePath Caminho de origem.
     * @param string $destinationPath Caminho de destino.
     * @param string|null $sourceBaseDirectory Base da origem; null usa o padrão.
     * @param string|null $destinationBaseDirectory Base do destino; null usa o padrão.
     * @param array{overwrite?: bool} $options 'overwrite' (bool, padrão false).
     * @return array{success: bool, status: string, mensagem: string, data: array{source_path?: string, destination?: array{path: string, relative_path: string, site_relative_path: string|null, url: string, base_directory: string, file_name: string, extension: string, size: int, modified_at: string, created_at: string}}, errors: array}
     * @throws Throwable Só com setThrowExceptions(true).
     */
    public static function move($sourcePath, $destinationPath, $sourceBaseDirectory = null, $destinationBaseDirectory = null, array $options = array())
    {
        try {
            $source = self::resolveFilePath(
                $sourcePath,
                $sourceBaseDirectory,
                true
            );

            $destination = self::resolveFilePath(
                $destinationPath,
                $destinationBaseDirectory,
                false
            );

            $overwrite = !empty($options['overwrite']);

            if (
                PlatformHelper::fileExists($destination) &&
                !$overwrite
            ) {
                throw new RuntimeException(
                    'Já existe um arquivo no destino.'
                );
            }

            if (
                $overwrite &&
                PlatformHelper::fileExists($destination) &&
                !PlatformHelper::fileDelete($destination)
            ) {
                throw new RuntimeException(
                    'Não foi possível substituir o arquivo de destino.'
                );
            }

            if (!PlatformHelper::fileMove($source, $destination)) {
                throw new RuntimeException(
                    'Não foi possível mover o arquivo.'
                );
            }

            @chmod(
                $destination,
                self::$filePermission
            );

            return self::result(
                true,
                'Arquivo movido com sucesso.',
                array(
                    'source_path' => $source,
                    'destination' => self::fileInfo(
                        $destination,
                        $destinationBaseDirectory
                    )
                )
            );
        } catch (Throwable $error) {
            return self::fail(
                __METHOD__,
                $error,
                'Não foi possível mover o arquivo.'
            );
        }
    }

    /**
     * Exclui um arquivo; os metadados do arquivo excluído voltam em data.
     *
     * @param string $path Caminho do arquivo.
     * @param string|null $baseDirectory Diretório base; null usa o padrão.
     * @return array{success: bool, status: string, mensagem: string, data: array{path?: string, relative_path?: string, site_relative_path?: string|null, url?: string, base_directory?: string, file_name?: string, extension?: string, size?: int, modified_at?: string, created_at?: string}, errors: array}
     * @throws Throwable Só com setThrowExceptions(true).
     */
    public static function delete($path, $baseDirectory = null)
    {
        try {
            $filePath = self::resolveFilePath(
                $path,
                $baseDirectory,
                true
            );

            $fileData = self::fileInfo(
                $filePath,
                $baseDirectory
            );

            if (!PlatformHelper::fileDelete($filePath)) {
                throw new RuntimeException(
                    'Não foi possível excluir o arquivo.'
                );
            }

            return self::result(
                true,
                'Arquivo excluído com sucesso.',
                $fileData
            );
        } catch (Throwable $error) {
            return self::fail(
                __METHOD__,
                $error,
                'Não foi possível excluir o arquivo.'
            );
        }
    }

    /**
     * Exclui um diretório e tudo que há dentro dele.
     *
     * O próprio diretório base só é excluído com $options['allow_base_directory'] = true.
     *
     * @param string $directory Caminho do diretório.
     * @param string|null $baseDirectory Diretório base; null usa o padrão.
     * @param array{allow_base_directory?: bool} $options 'allow_base_directory' (bool, padrão false).
     * @return array{success: bool, status: string, mensagem: string, data: array{path?: string}, errors: array}
     * @throws Throwable Só com setThrowExceptions(true).
     */
    public static function deleteDirectory($directory, $baseDirectory = null, array $options = array())
    {
        try {
            $baseDirectory = self::resolveBaseDirectory(
                $baseDirectory
            );

            $directoryPath = self::resolveDirectory(
                $directory,
                $baseDirectory,
                false
            );

            $allowBaseDirectory = !empty($options['allow_base_directory']);

            if (
                $directoryPath === $baseDirectory &&
                !$allowBaseDirectory
            ) {
                throw new RuntimeException(
                    'A exclusão do diretório base não é permitida.'
                );
            }

            if (!PlatformHelper::folderDelete($directoryPath)) {
                throw new RuntimeException(
                    'Não foi possível excluir o diretório.'
                );
            }

            return self::result(
                true,
                'Diretório excluído com sucesso.',
                array(
                    'path' => $directoryPath
                )
            );
        } catch (Throwable $error) {
            return self::fail(
                __METHOD__,
                $error,
                'Não foi possível excluir o diretório.'
            );
        }
    }

    /**
     * Lista os arquivos de um diretório com metadados de cada um (data.files).
     *
     * Opções: 'filter' (string, regex, padrão '.'), 'recursive' (bool|int, padrão false), 'exclude' (string[]),
     * 'exclude_filter' (string[]); por padrão ignora .svn, CVS, .DS_Store, __MACOSX e ocultos.
     *
     * @param string $directory Diretório a listar ('' é o próprio base).
     * @param string|null $baseDirectory Diretório base; null usa o padrão.
     * @param array{filter?: string, recursive?: bool|int, exclude?: string[], exclude_filter?: string[]} $options Opções de listagem.
     * @return array{success: bool, status: string, mensagem: string, data: array{directory?: string, total?: int, files?: array<int, array{path: string, relative_path: string, site_relative_path: string|null, url: string, base_directory: string, file_name: string, extension: string, size: int, modified_at: string, created_at: string}>}, errors: array}
     * @throws Throwable Só com setThrowExceptions(true).
     */
    public static function listFiles($directory = '', $baseDirectory = null, array $options = array())
    {
        try {
            $directoryPath = self::resolveDirectory(
                $directory,
                $baseDirectory,
                false
            );

            $filter = isset($options['filter'])
                ? (string) $options['filter']
                : '.';

            $recursive = isset($options['recursive'])
                ? $options['recursive']
                : false;

            $fullPath = true;

            $exclude = isset($options['exclude'])
                ? (array) $options['exclude']
                : array(
                    '.svn',
                    'CVS',
                    '.DS_Store',
                    '__MACOSX'
                );

            $excludeFilter = isset($options['exclude_filter'])
                ? $options['exclude_filter']
                : array(
                    '^\..*',
                    '.*~'
                );

            $files = PlatformHelper::files(
                $directoryPath,
                $filter,
                $recursive,
                $fullPath,
                $exclude,
                $excludeFilter
            );

            if (!is_array($files)) {
                $files = array();
            }

            $result = array();

            foreach ($files as $filePath) {
                try {
                    $result[] = self::fileInfo(
                        $filePath,
                        $baseDirectory
                    );
                } catch (Throwable $ignored) {
                }
            }

            return self::result(
                true,
                'Arquivos listados com sucesso.',
                array(
                    'directory' => $directoryPath,
                    'total' => count($result),
                    'files' => $result
                )
            );
        } catch (Throwable $error) {
            return self::fail(
                __METHOD__,
                $error,
                'Não foi possível listar os arquivos.'
            );
        }
    }

    /**
     * Lista os subdiretórios de um diretório (data.directories).
     *
     * Aceita as mesmas opções de listFiles().
     *
     * @param string $directory Diretório a listar ('' é o próprio base).
     * @param string|null $baseDirectory Diretório base; null usa o padrão.
     * @param array{filter?: string, recursive?: bool|int, exclude?: string[], exclude_filter?: string[]} $options Opções de listagem.
     * @return array{success: bool, status: string, mensagem: string, data: array{directory?: string, total?: int, directories?: array<int, array{path: string, relative_path: string, name: string}>}, errors: array}
     * @throws Throwable Só com setThrowExceptions(true).
     */
    public static function listDirectories($directory = '', $baseDirectory = null, array $options = array())
    {
        try {
            $directoryPath = self::resolveDirectory(
                $directory,
                $baseDirectory,
                false
            );

            $filter = isset($options['filter'])
                ? (string) $options['filter']
                : '.';

            $recursive = isset($options['recursive'])
                ? $options['recursive']
                : false;

            $fullPath = true;

            $exclude = isset($options['exclude'])
                ? (array) $options['exclude']
                : array(
                    '.svn',
                    'CVS',
                    '.DS_Store',
                    '__MACOSX'
                );

            $excludeFilter = isset($options['exclude_filter'])
                ? $options['exclude_filter']
                : array(
                    '^\..*',
                    '.*~'
                );

            $directories = PlatformHelper::folders(
                $directoryPath,
                $filter,
                $recursive,
                $fullPath,
                $exclude,
                $excludeFilter
            );

            if (!is_array($directories)) {
                $directories = array();
            }

            $result = array();

            foreach ($directories as $directoryItem) {
                $result[] = array(
                    'path' => self::normalizePath($directoryItem),
                    'relative_path' => self::relativePath(
                        $directoryItem,
                        $baseDirectory
                    ),
                    'name' => basename($directoryItem)
                );
            }

            return self::result(
                true,
                'Diretórios listados com sucesso.',
                array(
                    'directory' => $directoryPath,
                    'total' => count($result),
                    'directories' => $result
                )
            );
        } catch (Throwable $error) {
            return self::fail(
                __METHOD__,
                $error,
                'Não foi possível listar os diretórios.'
            );
        }
    }

    /**
     * Apaga os arquivos do diretório mais antigos que $days dias (pela data de modificação).
     *
     * Opções: 'recursive' (bool, padrão true), 'filter' (string, regex, padrão '.').
     *
     * @param string $directory Diretório a limpar.
     * @param int $days Idade mínima em dias (maior que zero).
     * @param string|null $baseDirectory Diretório base; null usa o padrão.
     * @param array{recursive?: bool, filter?: string} $options Opções de limpeza.
     * @return array{success: bool, status: string, mensagem: string, data: array{deleted_count?: int, failed_count?: int, deleted?: array<int, array{path: string, relative_path: string, site_relative_path: string|null, url: string, base_directory: string, file_name: string, extension: string, size: int, modified_at: string, created_at: string}>, failed?: array<int, array{path: string, relative_path: string, site_relative_path: string|null, url: string, base_directory: string, file_name: string, extension: string, size: int, modified_at: string, created_at: string}>}, errors: array}
     * @throws Throwable Só com setThrowExceptions(true).
     *
     * @example FileHelper::cleanOlderThan('tmp', 7);
     */
    public static function cleanOlderThan($directory, $days, $baseDirectory = null, array $options = array())
    {
        try {
            $days = (int) $days;

            if ($days <= 0) {
                throw new InvalidArgumentException(
                    'Quantidade de dias inválida.'
                );
            }

            $directoryPath = self::resolveDirectory(
                $directory,
                $baseDirectory,
                false
            );

            $recursive = isset($options['recursive'])
                ? $options['recursive']
                : true;

            $filter = isset($options['filter'])
                ? (string) $options['filter']
                : '.';

            $timestamp = time() - ($days * 86400);

            $files = PlatformHelper::files(
                $directoryPath,
                $filter,
                $recursive,
                true
            );

            if (!is_array($files)) {
                $files = array();
            }

            $deleted = array();
            $failed = array();

            foreach ($files as $filePath) {
                try {
                    $filePath = self::resolveFilePath(
                        $filePath,
                        $baseDirectory,
                        true
                    );

                    if (!self::isFileOlderThan($filePath, $timestamp)) {
                        continue;
                    }

                    $data = self::fileInfo(
                        $filePath,
                        $baseDirectory
                    );

                    if (!PlatformHelper::fileDelete($filePath)) {
                        $failed[] = $data;

                        continue;
                    }

                    $deleted[] = $data;
                } catch (Throwable $ignored) {
                }
            }

            return self::result(
                true,
                'Limpeza de arquivos concluída.',
                array(
                    'deleted_count' => count($deleted),
                    'failed_count' => count($failed),
                    'deleted' => $deleted,
                    'failed' => $failed
                )
            );
        } catch (Throwable $error) {
            return self::fail(
                __METHOD__,
                $error,
                'Não foi possível limpar arquivos antigos.'
            );
        }
    }

    /**
     * Cria um ZIP com os arquivos informados (exige a extensão ZipArchive).
     *
     * Opções: 'overwrite' (bool, padrão true), 'flat' (bool, guarda só o nome do arquivo, sem pastas),
     * 'source_base_directory' (string, base dos arquivos de origem; padrão $baseDirectory).
     * Arquivos inválidos são ignorados (data.ignored); falha se nenhum for adicionado.
     *
     * @param string $zipPath Caminho do ZIP a criar.
     * @param string[] $files Caminhos dos arquivos a incluir.
     * @param string|null $baseDirectory Diretório base; null usa o padrão.
     * @param array{overwrite?: bool, flat?: bool, source_base_directory?: string|null} $options Opções do ZIP.
     * @return array{success: bool, status: string, mensagem: string, data: array{zip?: array{path: string, relative_path: string, site_relative_path: string|null, url: string, base_directory: string, file_name: string, extension: string, size: int, modified_at: string, created_at: string}, added_count?: int, ignored_count?: int, ignored?: string[]}, errors: array}
     * @throws Throwable Só com setThrowExceptions(true).
     */
    public static function createZip($zipPath, array $files, $baseDirectory = null, array $options = array())
    {
        try {
            if (!class_exists('ZipArchive')) {
                throw new RuntimeException(
                    'A extensão ZipArchive do PHP não está disponível.'
                );
            }

            if (empty($files)) {
                throw new InvalidArgumentException(
                    'Informe ao menos um arquivo para gerar o ZIP.'
                );
            }

            $zipAbsolutePath = self::resolveFilePath(
                $zipPath,
                $baseDirectory,
                false
            );

            $overwrite = isset($options['overwrite'])
                ? (bool) $options['overwrite']
                : true;

            if (
                PlatformHelper::fileExists($zipAbsolutePath) &&
                !$overwrite
            ) {
                throw new RuntimeException(
                    'Já existe um arquivo ZIP com este nome.'
                );
            }

            if (
                $overwrite &&
                PlatformHelper::fileExists($zipAbsolutePath)
            ) {
                PlatformHelper::fileDelete($zipAbsolutePath);
            }

            $zip = new ZipArchive();

            $openResult = $zip->open(
                $zipAbsolutePath,
                ZipArchive::CREATE
            );

            if ($openResult !== true) {
                throw new RuntimeException(
                    'Não foi possível criar o arquivo ZIP.'
                );
            }

            $added = 0;
            $ignored = array();

            foreach ($files as $item) {
                $sourceBaseDirectory = isset($options['source_base_directory'])
                    ? $options['source_base_directory']
                    : $baseDirectory;

                try {
                    $sourcePath = self::resolveFilePath(
                        $item,
                        $sourceBaseDirectory,
                        true
                    );

                    $entryName = self::relativePath(
                        $sourcePath,
                        $sourceBaseDirectory
                    );

                    if (
                        isset($options['flat']) &&
                        $options['flat']
                    ) {
                        $entryName = basename($sourcePath);
                    }

                    if (
                        !$zip->addFile(
                            $sourcePath,
                            $entryName
                        )
                    ) {
                        $ignored[] = $sourcePath;

                        continue;
                    }

                    $added++;
                } catch (Throwable $ignoredError) {
                    $ignored[] = (string) $item;
                }
            }

            $zip->close();

            if ($added === 0) {
                if (PlatformHelper::fileExists($zipAbsolutePath)) {
                    PlatformHelper::fileDelete($zipAbsolutePath);
                }

                throw new RuntimeException(
                    'Nenhum arquivo pôde ser adicionado ao ZIP.'
                );
            }

            @chmod(
                $zipAbsolutePath,
                self::$filePermission
            );

            return self::result(
                true,
                'Arquivo ZIP criado com sucesso.',
                array(
                    'zip' => self::fileInfo(
                        $zipAbsolutePath,
                        $baseDirectory
                    ),
                    'added_count' => $added,
                    'ignored_count' => count($ignored),
                    'ignored' => $ignored
                )
            );
        } catch (Throwable $error) {
            return self::fail(
                __METHOD__,
                $error,
                'Não foi possível criar o arquivo ZIP.'
            );
        }
    }

    /**
     * Envia o arquivo ao navegador como download (ou inline), em blocos de 8 KB, e devolve true.
     *
     * Limpa os buffers de saída e envia os cabeçalhos HTTP; não encerra a execução (chame exit depois).
     * Opções: 'mime' (string; padrão detectado pelo conteúdo), 'inline' (bool; padrão false = attachment).
     * Diferente dos demais, devolve bool: false em erro (ou lança com setThrowExceptions(true)).
     *
     * @param string $path Caminho do arquivo.
     * @param string|null $downloadName Nome sugerido ao navegador; null usa o nome do arquivo.
     * @param string|null $baseDirectory Diretório base; null usa o padrão.
     * @param array{mime?: string, inline?: bool} $options Opções do download.
     * @return bool true se enviou; false em erro.
     * @throws Throwable Só com setThrowExceptions(true).
     *
     * @example FileHelper::stream('storage/relatorio.pdf', 'relatorio-2026.pdf'); exit;
     */
    public static function stream($path, $downloadName = null, $baseDirectory = null, array $options = array())
    {
        try {
            $filePath = self::resolveFilePath(
                $path,
                $baseDirectory,
                true
            );

            $fileData = self::fileInfo(
                $filePath,
                $baseDirectory
            );

            $downloadName = $downloadName === null
                ? $fileData['file_name']
                : self::fileName($downloadName);

            $mime = isset($options['mime'])
                ? trim((string) $options['mime'])
                : '';

            if ($mime === '') {
                if (function_exists('finfo_open')) {
                    $finfo = finfo_open(FILEINFO_MIME_TYPE);

                    if ($finfo !== false) {
                        $mime = finfo_file(
                            $finfo,
                            $filePath
                        );

                        finfo_close($finfo);
                    }
                }
            }

            if ($mime === false || $mime === '') {
                $mime = 'application/octet-stream';
            }

            $inline = !empty($options['inline']);

            $disposition = $inline
                ? 'inline'
                : 'attachment';

            while (ob_get_level() > 0) {
                ob_end_clean();
            }

            header('Content-Type: ' . $mime);
            header('Content-Length: ' . (int) $fileData['size']);
            header('Content-Transfer-Encoding: binary');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
            header(
                'Content-Disposition: ' .
                    $disposition .
                    '; filename="' .
                    addslashes($downloadName) .
                    '"' .
                    '; filename*=UTF-8\'\'' .
                    rawurlencode($downloadName)
            );

            $handle = fopen($filePath, 'rb');

            if ($handle === false) {
                throw new RuntimeException(
                    'Não foi possível abrir o arquivo para download.'
                );
            }

            while (!feof($handle)) {
                echo fread($handle, 8192);

                flush();
            }

            fclose($handle);

            return true;
        } catch (Throwable $error) {
            self::log(
                __METHOD__,
                $error
            );

            if (self::$throwExceptions) {
                throw $error;
            }

            return false;
        }
    }

    /**
     * Formata bytes em texto legível (B, KB, MB, GB, TB).
     *
     * @param int|float|string $bytes Tamanho em bytes (negativo vira 0).
     * @param int $precision Casas decimais.
     * @return string Ex.: '1.5 MB'.
     *
     * @example FileHelper::formatBytes(1572864); // '1.5 MB'
     */
    public static function formatBytes($bytes, $precision = 2)
    {
        $bytes = max(0, (int) $bytes);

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

    /**
     * Gera um nome de arquivo único: prefixo + data/hora + 32 caracteres aleatórios + extensão.
     *
     * O prefixo aceita só letras, números, _ e -; vazio vira 'arquivo'.
     *
     * @param string $prefix Prefixo do nome.
     * @param string $extension Extensão, com ou sem ponto.
     * @return string Ex.: 'arquivo_20260101120000_ab12....pdf'.
     */
    public static function randomFileName($prefix = 'arquivo', $extension = '')
    {
        return self::randomName(
            $prefix,
            $extension
        );
    }
}
