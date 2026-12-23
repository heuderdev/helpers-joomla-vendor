<?php

defined('_JEXEC') or die;

/**
 * Trilha de auditoria: grava quem fez o quê, em qual registro, com dados antes/depois (senhas e tokens mascarados).
 *
 * Grava na tabela de auditoria (padrão '#__audit_logs') via OrmTables e nunca interrompe a aplicação:
 * falhas viram log interno e o método devolve 0 (ou null/array vazio nas consultas).
 *
 * @see docs/audit-helper.html
 */
class AuditHelper
{
    /**
     * @var string Nível de severidade 'debug'.
     */
    const LEVEL_DEBUG = 'debug';

    /**
     * @var string Nível de severidade 'info'.
     */
    const LEVEL_INFO = 'info';

    /**
     * @var string Nível de severidade 'notice'.
     */
    const LEVEL_NOTICE = 'notice';

    /**
     * @var string Nível de severidade 'warning'.
     */
    const LEVEL_WARNING = 'warning';

    /**
     * @var string Nível de severidade 'error'.
     */
    const LEVEL_ERROR = 'error';

    /**
     * @var string Nível de severidade 'critical'.
     */
    const LEVEL_CRITICAL = 'critical';

    /**
     * @var string Status do resultado 'success'.
     */
    const STATUS_SUCCESS = 'success';

    /**
     * @var string Status do resultado 'failure'.
     */
    const STATUS_FAILURE = 'failure';

    /**
     * @var string Status do resultado 'denied'.
     */
    const STATUS_DENIED = 'denied';

    /**
     * @var string Status do resultado 'pending'.
     */
    const STATUS_PENDING = 'pending';

    /**
     * @var string Status do resultado 'cancelled'.
     */
    const STATUS_CANCELLED = 'cancelled';

    /**
     * @var string Nome de evento 'created'.
     */
    const EVENT_CREATED = 'created';

    /**
     * @var string Nome de evento 'updated'.
     */
    const EVENT_UPDATED = 'updated';

    /**
     * @var string Nome de evento 'deleted'.
     */
    const EVENT_DELETED = 'deleted';

    /**
     * @var string Nome de evento 'restored'.
     */
    const EVENT_RESTORED = 'restored';

    /**
     * @var string Nome de evento 'viewed'.
     */
    const EVENT_VIEWED = 'viewed';

    /**
     * @var string Nome de evento 'downloaded'.
     */
    const EVENT_DOWNLOADED = 'downloaded';

    /**
     * @var string Nome de evento 'exported'.
     */
    const EVENT_EXPORTED = 'exported';

    /**
     * @var string Nome de evento 'imported'.
     */
    const EVENT_IMPORTED = 'imported';

    /**
     * @var string Nome de evento 'uploaded'.
     */
    const EVENT_UPLOADED = 'uploaded';

    /**
     * @var string Nome de evento 'login'.
     */
    const EVENT_LOGIN = 'login';

    /**
     * @var string Nome de evento 'logout'.
     */
    const EVENT_LOGOUT = 'logout';

    /**
     * @var string Nome de evento 'login_failed'.
     */
    const EVENT_LOGIN_FAILED = 'login_failed';

    /**
     * @var string Nome de evento 'password_changed'.
     */
    const EVENT_PASSWORD_CHANGED = 'password_changed';

    /**
     * @var string Nome de evento 'password_reset'.
     */
    const EVENT_PASSWORD_RESET = 'password_reset';

    /**
     * @var string Nome de evento 'permission_changed'.
     */
    const EVENT_PERMISSION_CHANGED = 'permission_changed';

    /**
     * @var string Nome de evento 'status_changed'.
     */
    const EVENT_STATUS_CHANGED = 'status_changed';

    /**
     * @var string Nome de evento 'payment_created'.
     */
    const EVENT_PAYMENT_CREATED = 'payment_created';

    /**
     * @var string Nome de evento 'payment_confirmed'.
     */
    const EVENT_PAYMENT_CONFIRMED = 'payment_confirmed';

    /**
     * @var string Nome de evento 'payment_cancelled'.
     */
    const EVENT_PAYMENT_CANCELLED = 'payment_cancelled';

    /**
     * @var string Nome de evento 'payment_refunded'.
     */
    const EVENT_PAYMENT_REFUNDED = 'payment_refunded';

    /**
     * @var string Nome de evento 'webhook_received'.
     */
    const EVENT_WEBHOOK_RECEIVED = 'webhook_received';

    /**
     * @var string Nome de evento 'queue_created'.
     */
    const EVENT_QUEUE_CREATED = 'queue_created';

    /**
     * @var string Nome de evento 'queue_completed'.
     */
    const EVENT_QUEUE_COMPLETED = 'queue_completed';

    /**
     * @var string Nome de evento 'queue_failed'.
     */
    const EVENT_QUEUE_FAILED = 'queue_failed';

    /**
     * @var string Nome de evento 'security_denied'.
     */
    const EVENT_SECURITY_DENIED = 'security_denied';

    /**
     * @var string Nome de evento 'exception'.
     */
    const EVENT_EXCEPTION = 'exception';

    /**
     * @var string Nome de evento 'custom'.
     */
    const EVENT_CUSTOM = 'custom';

    private static $table = '#__audit_logs';

    private static $connection = null;

    private static $requestId = null;

    private static $sensitiveKeys = array(
        'password',
        'senha',
        'password_confirmation',
        'confirm_password',
        'token',
        'csrf',
        'form_token',
        'authorization',
        'bearer',
        'api_key',
        'apikey',
        'secret',
        'client_secret',
        'access_token',
        'refresh_token',
        'private_key',
        'credit_card',
        'card_number',
        'numero_cartao',
        'cvv',
        'cvc',
        'security_code',
        'cookie',
        'session',
        'sessid'
    );

    private static $maxTextLength = 5000;

    private static $maxDataLength = 250000;

    private static $enabled = true;

    private static function loadHelper($class)
    {
        if (!class_exists($class) && is_file(__DIR__ . '/' . $class . '.php')) {
            require_once __DIR__ . '/' . $class . '.php';
        }

        return class_exists($class);
    }

    private static function db()
    {
        if (self::$connection !== null && self::loadHelper('DbConnectionHelper')) {
            return DbConnectionHelper::get(self::$connection);
        }

        return JFactory::getDbo();
    }

    private static function app()
    {
        return JFactory::getApplication();
    }

    private static function agora()
    {
        return JFactory::getDate()->toSql();
    }

    private static function gerarUuid()
    {
        if (function_exists('random_bytes')) {
            $bytes = random_bytes(16);
        } elseif (function_exists('openssl_random_pseudo_bytes')) {
            $bytes = openssl_random_pseudo_bytes(16);
        } else {
            throw new RuntimeException('Não foi possível gerar UUID seguro.');
        }

        if ($bytes === false) {
            throw new RuntimeException('Não foi possível gerar UUID seguro.');
        }

        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf(
            '%s%s-%s-%s-%s-%s%s%s',
            str_split(bin2hex($bytes), 4)
        );
    }

    private static function registrarErroInterno($metodo, Throwable $erro)
    {
        JLog::add(
            '[' . $metodo . '] ' .
            $erro->getMessage() .
            ' | Arquivo: ' . $erro->getFile() .
            ' | Linha: ' . $erro->getLine(),
            JLog::ERROR,
            'audit_helper'
        );
    }

    private static function limitarTexto($valor, $limite = null)
    {
        if ($limite === null) {
            $limite = self::$maxTextLength;
        }

        $valor = (string) $valor;

        if (strlen($valor) <= $limite) {
            return $valor;
        }

        return substr($valor, 0, $limite) . '...[truncado]';
    }

    private static function jsonEncode($dados)
    {
        if ($dados === null) {
            return null;
        }

        $json = json_encode(
            $dados,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException(
                'Não foi possível converter os dados da auditoria para JSON.'
            );
        }

        return self::limitarTexto($json, self::$maxDataLength);
    }

    private static function normalizarChave($chave)
    {
        $chave = strtolower((string) $chave);
        $chave = str_replace(array('-', ' '), '_', $chave);

        return $chave;
    }

    private static function chaveSensivel($chave)
    {
        $chave = self::normalizarChave($chave);

        foreach (self::$sensitiveKeys as $sensivel) {
            if (
                $chave === $sensivel ||
                strpos($chave, $sensivel . '_') === 0 ||
                substr($chave, -strlen('_' . $sensivel)) === '_' . $sensivel ||
                strpos($chave, $sensivel) !== false
            ) {
                return true;
            }
        }

        return false;
    }

    private static function mascararValor($valor)
    {
        if (is_array($valor)) {
            return self::sanitizarDados($valor);
        }

        if (is_object($valor)) {
            return self::sanitizarDados((array) $valor);
        }

        if ($valor === null || $valor === '') {
            return $valor;
        }

        $valor = (string) $valor;
        $tamanho = strlen($valor);

        if ($tamanho <= 4) {
            return '****';
        }

        return str_repeat('*', max(4, $tamanho - 4)) . substr($valor, -4);
    }

    private static function sanitizarDados($dados)
    {
        if ($dados === null) {
            return null;
        }

        if (is_object($dados)) {
            $dados = (array) $dados;
        }

        if (!is_array($dados)) {
            return self::limitarTexto($dados);
        }

        $resultado = array();

        foreach ($dados as $chave => $valor) {
            if (self::chaveSensivel($chave)) {
                $resultado[$chave] = self::mascararValor($valor);

                continue;
            }

            if (is_array($valor) || is_object($valor)) {
                $resultado[$chave] = self::sanitizarDados($valor);

                continue;
            }

            $resultado[$chave] = self::limitarTexto($valor);
        }

        return $resultado;
    }

    private static function obterUsuario()
    {
        try {
            $usuario = JFactory::getUser();

            if (empty($usuario) || (int) $usuario->id <= 0) {
                return array(
                    'id'       => null,
                    'name'     => null,
                    'username' => null
                );
            }

            return array(
                'id'       => (int) $usuario->id,
                'name'     => self::limitarTexto($usuario->name, 255),
                'username' => self::limitarTexto($usuario->username, 255)
            );
        } catch (Throwable $erro) {
            self::registrarErroInterno(__METHOD__, $erro);

            return array(
                'id'       => null,
                'name'     => null,
                'username' => null
            );
        }
    }

    private static function obterIp()
    {
        $ip = '';

        if (!empty($_SERVER['REMOTE_ADDR'])) {
            $ip = trim((string) $_SERVER['REMOTE_ADDR']);
        }

        if ($ip === '') {
            return null;
        }

        return self::limitarTexto($ip, 64);
    }

    private static function obterUserAgent()
    {
        if (empty($_SERVER['HTTP_USER_AGENT'])) {
            return null;
        }

        return self::limitarTexto($_SERVER['HTTP_USER_AGENT'], 1000);
    }

    private static function obterReferer()
    {
        if (empty($_SERVER['HTTP_REFERER'])) {
            return null;
        }

        return self::limitarTexto($_SERVER['HTTP_REFERER'], 2000);
    }

    private static function obterMetodoRequisicao()
    {
        if (empty($_SERVER['REQUEST_METHOD'])) {
            return null;
        }

        return self::limitarTexto(
            strtoupper($_SERVER['REQUEST_METHOD']),
            10
        );
    }

    private static function obterUriRequisicao()
    {
        if (empty($_SERVER['REQUEST_URI'])) {
            return null;
        }

        return self::limitarTexto($_SERVER['REQUEST_URI'], 2000);
    }

    private static function validarEvento($evento)
    {
        $evento = trim((string) $evento);

        if ($evento === '') {
            throw new InvalidArgumentException('O evento da auditoria é obrigatório.');
        }

        if (!preg_match('/^[a-zA-Z0-9_.:-]+$/', $evento)) {
            throw new InvalidArgumentException('O evento da auditoria possui caracteres inválidos.');
        }

        return self::limitarTexto($evento, 120);
    }

    private static function validarCategoria($categoria)
    {
        $categoria = trim((string) $categoria);

        if ($categoria === '') {
            $categoria = 'sistema';
        }

        if (!preg_match('/^[a-zA-Z0-9_.:-]+$/', $categoria)) {
            $categoria = 'sistema';
        }

        return self::limitarTexto($categoria, 100);
    }

    private static function validarLevel($level)
    {
        $level = strtolower(trim((string) $level));

        $levelsPermitidos = array(
            self::LEVEL_DEBUG,
            self::LEVEL_INFO,
            self::LEVEL_NOTICE,
            self::LEVEL_WARNING,
            self::LEVEL_ERROR,
            self::LEVEL_CRITICAL
        );

        if (!in_array($level, $levelsPermitidos, true)) {
            return self::LEVEL_INFO;
        }

        return $level;
    }

    private static function validarStatus($status)
    {
        $status = strtolower(trim((string) $status));

        $statusPermitidos = array(
            self::STATUS_SUCCESS,
            self::STATUS_FAILURE,
            self::STATUS_DENIED,
            self::STATUS_PENDING,
            self::STATUS_CANCELLED
        );

        if (!in_array($status, $statusPermitidos, true)) {
            return self::STATUS_SUCCESS;
        }

        return $status;
    }

    private static function diferencaDados(array $antes, array $depois)
    {
        $resultado = array();

        $chaves = array_unique(
            array_merge(
                array_keys($antes),
                array_keys($depois)
            )
        );

        foreach ($chaves as $chave) {
            $existeAntes = array_key_exists($chave, $antes);
            $existeDepois = array_key_exists($chave, $depois);

            $valorAntes = $existeAntes ? $antes[$chave] : null;
            $valorDepois = $existeDepois ? $depois[$chave] : null;

            if ($valorAntes === $valorDepois) {
                continue;
            }

            if (
                is_array($valorAntes) ||
                is_object($valorAntes) ||
                is_array($valorDepois) ||
                is_object($valorDepois)
            ) {
                $valorAntesArray = is_array($valorAntes)
                    ? $valorAntes
                    : (array) $valorAntes;

                $valorDepoisArray = is_array($valorDepois)
                    ? $valorDepois
                    : (array) $valorDepois;

                $resultado[$chave] = self::diferencaDados(
                    $valorAntesArray,
                    $valorDepoisArray
                );

                continue;
            }

            $resultado[$chave] = array(
                'antes' => $valorAntes,
                'depois' => $valorDepois
            );
        }

        return $resultado;
    }

    private static function inserir(array $dados)
    {
        if (!self::loadHelper('OrmTables')) {
            throw new RuntimeException('AuditHelper exige OrmTables para inserir logs.');
        }

        $orm = OrmTables::table(self::$table, array(
            'connection' => self::$connection,
            'timestamps' => false
        ));

        $registro = $orm->create($dados);

        return (int) $registro->id;
    }

    /**
     * Liga ou desliga a auditoria; desligada, log() não grava nada e devolve 0.
     *
     * @param bool $enabled
     * @return void
     */
    public static function setEnabled($enabled)
    {
        self::$enabled = (bool) $enabled;
    }

    /**
     * Define a tabela de auditoria (padrão '#__audit_logs').
     *
     * @param string $table Nome com letras, números, '_' e '#'.
     * @return void
     * @throws InvalidArgumentException Se vazio ou com caracteres inválidos.
     */
    public static function setTable($table)
    {
        $table = trim((string) $table);

        if ($table === '') {
            throw new InvalidArgumentException('A tabela de auditoria é obrigatória.');
        }

        if (!preg_match('/^[#_a-zA-Z0-9]+$/', $table)) {
            throw new InvalidArgumentException('Nome de tabela de auditoria inválido.');
        }

        self::$table = $table;
    }

    /**
     * Define a conexão (DbConnectionHelper) usada pela tabela de auditoria.
     *
     * @param string|null $connection Nome da conexão; null usa a padrão.
     * @return void
     */
    public static function setConnection($connection)
    {
        self::$connection = $connection;
    }

    /**
     * Conexão da auditoria definida por setConnection().
     *
     * @return string|null
     */
    public static function getConnection()
    {
        return self::$connection;
    }

    /**
     * ID (UUID v4) da requisição atual, gerado na primeira chamada e gravado em todos os registros.
     *
     * @return string
     */
    public static function getRequestId()
    {
        if (self::$requestId === null) {
            self::$requestId = self::gerarUuid();
        }

        return self::$requestId;
    }

    /**
     * Define o ID da requisição (cortado em 36 caracteres), por exemplo para casar com o LogHelper.
     *
     * @param string $requestId
     * @return void
     * @throws InvalidArgumentException Se vazio.
     */
    public static function setRequestId($requestId)
    {
        $requestId = trim((string) $requestId);

        if ($requestId === '') {
            throw new InvalidArgumentException('Request ID inválido.');
        }

        self::$requestId = self::limitarTexto($requestId, 36);
    }

    /**
     * Registra mais uma chave sensível a ser mascarada nos dados (normalizada em minúsculas, '-' e espaço viram '_').
     *
     * Chave vazia é ignorada.
     *
     * @param string $key Ex.: 'cpf'.
     * @return void
     */
    public static function addSensitiveKey($key)
    {
        $key = self::normalizarChave($key);

        if ($key === '') {
            return;
        }

        if (!in_array($key, self::$sensitiveKeys, true)) {
            self::$sensitiveKeys[] = $key;
        }
    }

    /**
     * Mascara chaves sensíveis e corta textos longos dos dados, como é feito antes de gravar.
     *
     * @param mixed $dados Array, objeto ou valor.
     * @return mixed Array sanitizado, null, ou texto cortado.
     */
    public static function sanitize($dados)
    {
        return self::sanitizarDados($dados);
    }

    /**
     * Diferença entre dois conjuntos de dados (já sanitizados).
     *
     * Cada campo alterado vira ['antes' => x, 'depois' => y]; arrays aninhados geram diferenças aninhadas.
     *
     * @param array<string, mixed> $antes
     * @param array<string, mixed> $depois
     * @return array<string, mixed> Só os campos que mudaram.
     */
    public static function diff(array $antes, array $depois)
    {
        return self::diferencaDados(
            self::sanitizarDados($antes),
            self::sanitizarDados($depois)
        );
    }

    /**
     * Grava um evento de auditoria.
     *
     * Opções ($opcoes) de log(): 'user' (array{id?: int, name?: string|null, username?: string|null}), 'before'/'after' (dados antes/depois;
     * sensíveis são mascarados), 'metadata' (array), 'only_changes' (bool), 'request_id', 'category', 'level', 'status', 'entity_type',
     * 'entity_id', 'parent_entity_type', 'parent_entity_id', 'ip_address', 'user_agent', 'request_method', 'request_uri', 'referer', 'description'.
     *
     * @param string $evento Nome do evento (letras, números e _ . : -); veja as constantes EVENT_*.
     * @param array<string, mixed> $opcoes Opções do evento (veja acima).
     * @return int ID do registro gravado, ou 0 se desligada ou se a gravação falhar (inclui evento inválido; nunca lança).
     *
     * @example AuditHelper::log('pedido_enviado', array('entity_type' => 'pedido', 'entity_id' => 15));
     */
    public static function log($evento, array $opcoes = array())
    {
        if (!self::$enabled) {
            return 0;
        }

        try {
            $usuario = isset($opcoes['user'])
                ? (array) $opcoes['user']
                : self::obterUsuario();

            $antes = isset($opcoes['before'])
                ? self::sanitizarDados($opcoes['before'])
                : null;

            $depois = isset($opcoes['after'])
                ? self::sanitizarDados($opcoes['after'])
                : null;

            $metadata = isset($opcoes['metadata'])
                ? self::sanitizarDados($opcoes['metadata'])
                : array();

            if (
                isset($opcoes['only_changes']) &&
                $opcoes['only_changes'] === true &&
                is_array($antes) &&
                is_array($depois)
            ) {
                $metadata['changes'] = self::diferencaDados($antes, $depois);
            }

            $dados = array(
                'uuid'               => self::gerarUuid(),
                'request_id'         => isset($opcoes['request_id'])
                    ? self::limitarTexto($opcoes['request_id'], 36)
                    : self::getRequestId(),
                'event'              => self::validarEvento($evento),
                'category'           => self::validarCategoria(
                    isset($opcoes['category'])
                        ? $opcoes['category']
                        : 'sistema'
                ),
                'level'              => self::validarLevel(
                    isset($opcoes['level'])
                        ? $opcoes['level']
                        : self::LEVEL_INFO
                ),
                'status'             => self::validarStatus(
                    isset($opcoes['status'])
                        ? $opcoes['status']
                        : self::STATUS_SUCCESS
                ),
                'entity_type'        => isset($opcoes['entity_type'])
                    ? self::limitarTexto($opcoes['entity_type'], 120)
                    : null,
                'entity_id'          => isset($opcoes['entity_id'])
                    ? self::limitarTexto($opcoes['entity_id'], 120)
                    : null,
                'parent_entity_type' => isset($opcoes['parent_entity_type'])
                    ? self::limitarTexto($opcoes['parent_entity_type'], 120)
                    : null,
                'parent_entity_id'   => isset($opcoes['parent_entity_id'])
                    ? self::limitarTexto($opcoes['parent_entity_id'], 120)
                    : null,
                'user_id'            => isset($usuario['id']) && (int) $usuario['id'] > 0
                    ? (int) $usuario['id']
                    : null,
                'user_name'          => isset($usuario['name'])
                    ? self::limitarTexto($usuario['name'], 255)
                    : null,
                'user_username'      => isset($usuario['username'])
                    ? self::limitarTexto($usuario['username'], 255)
                    : null,
                'ip_address'         => isset($opcoes['ip_address'])
                    ? self::limitarTexto($opcoes['ip_address'], 64)
                    : self::obterIp(),
                'user_agent'         => isset($opcoes['user_agent'])
                    ? self::limitarTexto($opcoes['user_agent'], 1000)
                    : self::obterUserAgent(),
                'request_method'     => isset($opcoes['request_method'])
                    ? self::limitarTexto($opcoes['request_method'], 10)
                    : self::obterMetodoRequisicao(),
                'request_uri'        => isset($opcoes['request_uri'])
                    ? self::limitarTexto($opcoes['request_uri'], 2000)
                    : self::obterUriRequisicao(),
                'referer'            => isset($opcoes['referer'])
                    ? self::limitarTexto($opcoes['referer'], 2000)
                    : self::obterReferer(),
                'description'        => isset($opcoes['description'])
                    ? self::limitarTexto($opcoes['description'], 5000)
                    : null,
                'before_data'        => self::jsonEncode($antes),
                'after_data'         => self::jsonEncode($depois),
                'metadata'           => self::jsonEncode($metadata),
                'created_at'         => self::agora()
            );

            return self::inserir($dados);
        } catch (Throwable $erro) {
            self::registrarErroInterno(__METHOD__, $erro);

            return 0;
        }
    }

    /**
     * Registra a criação de um registro (evento 'created', categoria 'crud').
     *
     * @param string $entityType Tipo da entidade (ex.: 'pedido').
     * @param int|string $entityId ID da entidade.
     * @param mixed $dadosDepois Dados criados.
     * @param array<string, mixed> $opcoes Mesmas opções de log().
     * @return int ID do registro gravado, ou 0 se a auditoria estiver desligada ou a gravação falhar (nunca lança).
     *
     * @example AuditHelper::created('pedido', $id, $dados);
     */
    public static function created($entityType, $entityId, $dadosDepois = array(), array $opcoes = array())
    {
        $opcoes['entity_type'] = $entityType;
        $opcoes['entity_id'] = $entityId;
        $opcoes['after'] = $dadosDepois;
        $opcoes['category'] = isset($opcoes['category'])
            ? $opcoes['category']
            : 'crud';
        $opcoes['description'] = isset($opcoes['description'])
            ? $opcoes['description']
            : 'Registro criado.';

        return self::log(self::EVENT_CREATED, $opcoes);
    }

    /**
     * Registra a alteração de um registro (evento 'updated'), guardando só os campos que mudaram em metadata.changes.
     *
     * @param string     $entityType Tipo da entidade (ex.: 'pedido').
     * @param int|string $entityId   ID da entidade.
     * @param array<string, mixed> $dadosAntes
     * @param array<string, mixed> $dadosDepois
     * @param array<string, mixed> $opcoes Mesmas opções de log().
     * @return int ID do registro gravado, ou 0 se a auditoria estiver desligada ou a gravação falhar (nunca lança).
     *
     * @example AuditHelper::updated('pedido', $id, $antes, $depois);
     */
    public static function updated($entityType, $entityId, array $dadosAntes, array $dadosDepois, array $opcoes = array())
    {
        $opcoes['entity_type'] = $entityType;
        $opcoes['entity_id'] = $entityId;
        $opcoes['before'] = $dadosAntes;
        $opcoes['after'] = $dadosDepois;
        $opcoes['only_changes'] = true;
        $opcoes['category'] = isset($opcoes['category'])
            ? $opcoes['category']
            : 'crud';
        $opcoes['description'] = isset($opcoes['description'])
            ? $opcoes['description']
            : 'Registro atualizado.';

        return self::log(self::EVENT_UPDATED, $opcoes);
    }

    /**
     * Registra a exclusão de um registro (evento 'deleted').
     *
     * @param string     $entityType Tipo da entidade (ex.: 'pedido').
     * @param int|string $entityId   ID da entidade.
     * @param mixed $dadosAntes Dados do registro excluído.
     * @param array<string, mixed> $opcoes Mesmas opções de log().
     * @return int ID do registro gravado, ou 0 se a auditoria estiver desligada ou a gravação falhar (nunca lança).
     */
    public static function deleted($entityType, $entityId, $dadosAntes = array(), array $opcoes = array())
    {
        $opcoes['entity_type'] = $entityType;
        $opcoes['entity_id'] = $entityId;
        $opcoes['before'] = $dadosAntes;
        $opcoes['category'] = isset($opcoes['category'])
            ? $opcoes['category']
            : 'crud';
        $opcoes['description'] = isset($opcoes['description'])
            ? $opcoes['description']
            : 'Registro excluído.';

        return self::log(self::EVENT_DELETED, $opcoes);
    }

    /**
     * Registra a restauração de um registro (evento 'restored').
     *
     * @param string     $entityType Tipo da entidade (ex.: 'pedido').
     * @param int|string $entityId   ID da entidade.
     * @param mixed $dadosDepois Dados restaurados.
     * @param array<string, mixed> $opcoes Mesmas opções de log().
     * @return int ID do registro gravado, ou 0 se a auditoria estiver desligada ou a gravação falhar (nunca lança).
     */
    public static function restored($entityType, $entityId, $dadosDepois = array(), array $opcoes = array())
    {
        $opcoes['entity_type'] = $entityType;
        $opcoes['entity_id'] = $entityId;
        $opcoes['after'] = $dadosDepois;
        $opcoes['category'] = isset($opcoes['category'])
            ? $opcoes['category']
            : 'crud';
        $opcoes['description'] = isset($opcoes['description'])
            ? $opcoes['description']
            : 'Registro restaurado.';

        return self::log(self::EVENT_RESTORED, $opcoes);
    }

    /**
     * Registra a visualização de um registro (evento 'viewed', categoria 'consulta').
     *
     * @param string     $entityType Tipo da entidade (ex.: 'pedido').
     * @param int|string $entityId   ID da entidade.
     * @param array<string, mixed> $opcoes Mesmas opções de log().
     * @return int ID do registro gravado, ou 0 se a auditoria estiver desligada ou a gravação falhar (nunca lança).
     */
    public static function viewed($entityType, $entityId, array $opcoes = array())
    {
        $opcoes['entity_type'] = $entityType;
        $opcoes['entity_id'] = $entityId;
        $opcoes['category'] = isset($opcoes['category'])
            ? $opcoes['category']
            : 'consulta';
        $opcoes['description'] = isset($opcoes['description'])
            ? $opcoes['description']
            : 'Registro visualizado.';

        return self::log(self::EVENT_VIEWED, $opcoes);
    }

    /**
     * Registra o envio de um arquivo (evento 'uploaded'); os dados do arquivo vão em 'after'.
     *
     * @param string     $entityType Tipo da entidade (ex.: 'pedido').
     * @param int|string $entityId   ID da entidade.
     * @param array<string, mixed> $arquivo Dados do arquivo (nome, tamanho...).
     * @param array<string, mixed> $opcoes Mesmas opções de log().
     * @return int ID do registro gravado, ou 0 se a auditoria estiver desligada ou a gravação falhar (nunca lança).
     */
    public static function uploaded($entityType, $entityId, array $arquivo, array $opcoes = array())
    {
        $opcoes['entity_type'] = $entityType;
        $opcoes['entity_id'] = $entityId;
        $opcoes['after'] = $arquivo;
        $opcoes['category'] = isset($opcoes['category'])
            ? $opcoes['category']
            : 'arquivo';
        $opcoes['description'] = isset($opcoes['description'])
            ? $opcoes['description']
            : 'Arquivo enviado.';

        return self::log(self::EVENT_UPLOADED, $opcoes);
    }

    /**
     * Registra o download de um arquivo (evento 'downloaded'); os dados do arquivo vão em metadata.arquivo.
     *
     * @param string     $entityType Tipo da entidade (ex.: 'pedido').
     * @param int|string $entityId   ID da entidade.
     * @param array<string, mixed> $arquivo Dados do arquivo.
     * @param array<string, mixed> $opcoes Mesmas opções de log().
     * @return int ID do registro gravado, ou 0 se a auditoria estiver desligada ou a gravação falhar (nunca lança).
     */
    public static function downloaded($entityType, $entityId, array $arquivo = array(), array $opcoes = array())
    {
        $opcoes['entity_type'] = $entityType;
        $opcoes['entity_id'] = $entityId;
        $opcoes['metadata'] = array_merge(
            isset($opcoes['metadata']) && is_array($opcoes['metadata'])
                ? $opcoes['metadata']
                : array(),
            array(
                'arquivo' => $arquivo
            )
        );
        $opcoes['category'] = isset($opcoes['category'])
            ? $opcoes['category']
            : 'arquivo';
        $opcoes['description'] = isset($opcoes['description'])
            ? $opcoes['description']
            : 'Arquivo baixado.';

        return self::log(self::EVENT_DOWNLOADED, $opcoes);
    }

    /**
     * Registra uma exportação de dados (evento 'exported'); os detalhes vão em metadata.exportacao.
     *
     * @param string $entityType Tipo da entidade exportada.
     * @param array<string, mixed> $dadosExportacao Detalhes (formato, filtros, total...).
     * @param array<string, mixed> $opcoes Mesmas opções de log().
     * @return int ID do registro gravado, ou 0 se a auditoria estiver desligada ou a gravação falhar (nunca lança).
     */
    public static function exported($entityType, array $dadosExportacao = array(), array $opcoes = array())
    {
        $opcoes['entity_type'] = $entityType;
        $opcoes['metadata'] = array_merge(
            isset($opcoes['metadata']) && is_array($opcoes['metadata'])
                ? $opcoes['metadata']
                : array(),
            array(
                'exportacao' => $dadosExportacao
            )
        );
        $opcoes['category'] = isset($opcoes['category'])
            ? $opcoes['category']
            : 'exportacao';
        $opcoes['description'] = isset($opcoes['description'])
            ? $opcoes['description']
            : 'Dados exportados.';

        return self::log(self::EVENT_EXPORTED, $opcoes);
    }

    /**
     * Registra uma importação de dados (evento 'imported'); os detalhes vão em metadata.importacao.
     *
     * @param string $entityType Tipo da entidade importada.
     * @param array<string, mixed> $dadosImportacao Detalhes (arquivo, total, erros...).
     * @param array<string, mixed> $opcoes Mesmas opções de log().
     * @return int ID do registro gravado, ou 0 se a auditoria estiver desligada ou a gravação falhar (nunca lança).
     */
    public static function imported($entityType, array $dadosImportacao = array(), array $opcoes = array())
    {
        $opcoes['entity_type'] = $entityType;
        $opcoes['metadata'] = array_merge(
            isset($opcoes['metadata']) && is_array($opcoes['metadata'])
                ? $opcoes['metadata']
                : array(),
            array(
                'importacao' => $dadosImportacao
            )
        );
        $opcoes['category'] = isset($opcoes['category'])
            ? $opcoes['category']
            : 'importacao';
        $opcoes['description'] = isset($opcoes['description'])
            ? $opcoes['description']
            : 'Dados importados.';

        return self::log(self::EVENT_IMPORTED, $opcoes);
    }

    /**
     * Registra a mudança de status de um registro (evento 'status_changed'), com o status anterior e o novo.
     *
     * @param string     $entityType Tipo da entidade (ex.: 'pedido').
     * @param int|string $entityId   ID da entidade.
     * @param mixed $statusAnterior
     * @param mixed $statusNovo
     * @param array<string, mixed> $opcoes Mesmas opções de log().
     * @return int ID do registro gravado, ou 0 se a auditoria estiver desligada ou a gravação falhar (nunca lança).
     *
     * @example AuditHelper::statusChanged('pedido', $id, 'pendente', 'pago');
     */
    public static function statusChanged($entityType, $entityId, $statusAnterior, $statusNovo, array $opcoes = array())
    {
        $opcoes['entity_type'] = $entityType;
        $opcoes['entity_id'] = $entityId;
        $opcoes['before'] = array(
            'status' => $statusAnterior
        );
        $opcoes['after'] = array(
            'status' => $statusNovo
        );
        $opcoes['only_changes'] = true;
        $opcoes['category'] = isset($opcoes['category'])
            ? $opcoes['category']
            : 'status';
        $opcoes['description'] = isset($opcoes['description'])
            ? $opcoes['description']
            : 'Status alterado.';

        return self::log(self::EVENT_STATUS_CHANGED, $opcoes);
    }

    /**
     * Registra um evento de pagamento; os dados vão em metadata.pagamento.
     *
     * @param string $evento Um de EVENT_PAYMENT_CREATED, _CONFIRMED, _CANCELLED, _REFUNDED; outro valor vira payment_created.
     * @param string     $entityType Tipo da entidade (ex.: 'pedido').
     * @param int|string $entityId   ID da entidade.
     * @param array<string, mixed> $dadosPagamento
     * @param array<string, mixed> $opcoes Mesmas opções de log().
     * @return int ID do registro gravado, ou 0 se a auditoria estiver desligada ou a gravação falhar (nunca lança).
     */
    public static function payment($evento, $entityType, $entityId, array $dadosPagamento = array(), array $opcoes = array())
    {
        $eventosPermitidos = array(
            self::EVENT_PAYMENT_CREATED,
            self::EVENT_PAYMENT_CONFIRMED,
            self::EVENT_PAYMENT_CANCELLED,
            self::EVENT_PAYMENT_REFUNDED
        );

        if (!in_array($evento, $eventosPermitidos, true)) {
            $evento = self::EVENT_PAYMENT_CREATED;
        }

        $opcoes['entity_type'] = $entityType;
        $opcoes['entity_id'] = $entityId;
        $opcoes['metadata'] = array_merge(
            isset($opcoes['metadata']) && is_array($opcoes['metadata'])
                ? $opcoes['metadata']
                : array(),
            array(
                'pagamento' => $dadosPagamento
            )
        );
        $opcoes['category'] = isset($opcoes['category'])
            ? $opcoes['category']
            : 'pagamento';
        $opcoes['description'] = isset($opcoes['description'])
            ? $opcoes['description']
            : 'Evento de pagamento registrado.';

        return self::log($evento, $opcoes);
    }

    /**
     * Registra uma ação bloqueada por segurança (categoria 'seguranca', nível warning, status 'denied').
     *
     * @param string $evento Nome do evento (ex.: AuditHelper::EVENT_SECURITY_DENIED).
     * @param array<string, mixed> $opcoes Mesmas opções de log().
     * @return int ID do registro gravado, ou 0 se a auditoria estiver desligada ou a gravação falhar (nunca lança).
     */
    public static function securityDenied($evento, array $opcoes = array())
    {
        $opcoes['category'] = isset($opcoes['category'])
            ? $opcoes['category']
            : 'seguranca';
        $opcoes['level'] = isset($opcoes['level'])
            ? $opcoes['level']
            : self::LEVEL_WARNING;
        $opcoes['status'] = self::STATUS_DENIED;
        $opcoes['description'] = isset($opcoes['description'])
            ? $opcoes['description']
            : 'Ação bloqueada por política de segurança.';

        return self::log($evento, $opcoes);
    }

    /**
     * Registra um login (event 'login', ou 'login_failed' quando $sucesso é false).
     *
     * O usuário vem de $userId; nome e username podem vir em 'user_name' e 'user_username' de $opcoes.
     *
     * @param int $userId ID do usuário.
     * @param bool $sucesso false registra 'login_failed' (nível warning, status failure).
     * @param array<string, mixed> $opcoes Mesmas opções de log(). Aceita também 'user_name' e 'user_username'.
     * @return int ID do registro gravado, ou 0 se a auditoria estiver desligada ou a gravação falhar (nunca lança).
     */
    public static function login($userId, $sucesso = true, array $opcoes = array())
    {
        $opcoes['user'] = array(
            'id' => (int) $userId,
            'name' => isset($opcoes['user_name']) ? $opcoes['user_name'] : null,
            'username' => isset($opcoes['user_username']) ? $opcoes['user_username'] : null
        );
        $opcoes['category'] = isset($opcoes['category'])
            ? $opcoes['category']
            : 'autenticacao';
        $opcoes['status'] = $sucesso
            ? self::STATUS_SUCCESS
            : self::STATUS_FAILURE;
        $opcoes['level'] = $sucesso
            ? self::LEVEL_INFO
            : self::LEVEL_WARNING;
        $opcoes['description'] = isset($opcoes['description'])
            ? $opcoes['description']
            : ($sucesso ? 'Login realizado.' : 'Tentativa de login sem sucesso.');

        return self::log(
            $sucesso ? self::EVENT_LOGIN : self::EVENT_LOGIN_FAILED,
            $opcoes
        );
    }

    /**
     * Registra um logout (evento 'logout').
     *
     * @param int $userId ID do usuário.
     * @param array<string, mixed> $opcoes Mesmas opções de log(); aceita também 'user_name' e 'user_username'.
     * @return int ID do registro gravado, ou 0 se a auditoria estiver desligada ou a gravação falhar (nunca lança).
     */
    public static function logout($userId, array $opcoes = array())
    {
        $opcoes['user'] = array(
            'id' => (int) $userId,
            'name' => isset($opcoes['user_name']) ? $opcoes['user_name'] : null,
            'username' => isset($opcoes['user_username']) ? $opcoes['user_username'] : null
        );
        $opcoes['category'] = isset($opcoes['category'])
            ? $opcoes['category']
            : 'autenticacao';
        $opcoes['description'] = isset($opcoes['description'])
            ? $opcoes['description']
            : 'Logout realizado.';

        return self::log(self::EVENT_LOGOUT, $opcoes);
    }

    /**
     * Registra um evento da fila (entity_type 'queue_job'); os dados do job vão em metadata.job.
     *
     * @param string $evento Um de EVENT_QUEUE_CREATED, _COMPLETED, _FAILED; outro valor vira queue_created.
     * @param int|string $jobId ID do job.
     * @param array<string, mixed> $dadosJob
     * @param array<string, mixed> $opcoes Mesmas opções de log().
     * @return int ID do registro gravado, ou 0 se a auditoria estiver desligada ou a gravação falhar (nunca lança).
     */
    public static function queue($evento, $jobId, array $dadosJob = array(), array $opcoes = array())
    {
        $eventosPermitidos = array(
            self::EVENT_QUEUE_CREATED,
            self::EVENT_QUEUE_COMPLETED,
            self::EVENT_QUEUE_FAILED
        );

        if (!in_array($evento, $eventosPermitidos, true)) {
            $evento = self::EVENT_QUEUE_CREATED;
        }

        $opcoes['entity_type'] = 'queue_job';
        $opcoes['entity_id'] = $jobId;
        $opcoes['metadata'] = array_merge(
            isset($opcoes['metadata']) && is_array($opcoes['metadata'])
                ? $opcoes['metadata']
                : array(),
            array(
                'job' => $dadosJob
            )
        );
        $opcoes['category'] = isset($opcoes['category'])
            ? $opcoes['category']
            : 'fila';
        $opcoes['description'] = isset($opcoes['description'])
            ? $opcoes['description']
            : 'Evento da fila registrado.';

        return self::log($evento, $opcoes);
    }

    /**
     * Registra uma exceção capturada (nível error, status failure); classe, código, mensagem, arquivo e linha vão em metadata.exception.
     *
     * @param Throwable $erro
     * @param array<string, mixed> $opcoes Mesmas opções de log().
     * @return int ID do registro gravado, ou 0 se a auditoria estiver desligada ou a gravação falhar (nunca lança).
     */
    public static function exception(Throwable $erro, array $opcoes = array())
    {
        $metadata = isset($opcoes['metadata']) && is_array($opcoes['metadata'])
            ? $opcoes['metadata']
            : array();

        $metadata['exception'] = array(
            'classe' => get_class($erro),
            'codigo' => (int) $erro->getCode(),
            'mensagem' => $erro->getMessage(),
            'arquivo' => $erro->getFile(),
            'linha' => $erro->getLine()
        );

        $opcoes['metadata'] = $metadata;
        $opcoes['category'] = isset($opcoes['category'])
            ? $opcoes['category']
            : 'erro';
        $opcoes['level'] = isset($opcoes['level'])
            ? $opcoes['level']
            : self::LEVEL_ERROR;
        $opcoes['status'] = self::STATUS_FAILURE;
        $opcoes['description'] = isset($opcoes['description'])
            ? $opcoes['description']
            : 'Exceção capturada pela aplicação.';

        return self::log(self::EVENT_EXCEPTION, $opcoes);
    }

    /**
     * Registra um evento próprio; equivale a log().
     *
     * @param string $evento Nome do evento.
     * @param array<string, mixed> $opcoes Mesmas opções de log().
     * @return int ID do registro gravado, ou 0 se a auditoria estiver desligada ou a gravação falhar (nunca lança).
     */
    public static function custom($evento, array $opcoes = array())
    {
        return self::log($evento, $opcoes);
    }

    /**
     * Busca um registro de auditoria pelo ID.
     *
     * @param int $id
     * @return object|null Linha do banco, ou null se não existir, o ID for inválido ou ocorrer erro (não lança).
     */
    public static function find($id)
    {
        try {
            $id = (int) $id;

            if ($id <= 0) {
                return null;
            }

            if (!self::loadHelper('OrmTables')) {
                throw new RuntimeException('AuditHelper exige OrmTables.');
            }

            $orm = OrmTables::table(self::$table, array(
                'connection' => self::$connection,
                'timestamps' => false
            ));

            return $orm->find($id);
        } catch (Throwable $erro) {
            self::registrarErroInterno(__METHOD__, $erro);

            return null;
        }
    }

    /**
     * Lista registros de auditoria, do mais recente para o mais antigo.
     *
     * Filtros: 'event', 'category', 'status', 'level', 'entity_type', 'entity_id', 'user_id' (int), 'request_id',
     * 'date_start'/'date_end' (created_at, inclusive) e 'search' (busca em descrição, evento, entity_id e usuário).
     *
     * @param array<string, mixed> $filters Filtros (veja acima).
     * @param int $limit Máximo de linhas (1 a 200).
     * @param int $offset Quantas linhas pular.
     * @return array<int, object> Linhas; array vazio em erro (não lança).
     */
    public static function list(array $filters = array(), $limit = 50, $offset = 0)
    {
        try {
            $limit = min(200, max(1, (int) $limit));
            $offset = max(0, (int) $offset);

            if (!self::loadHelper('OrmTables')) {
                throw new RuntimeException('AuditHelper exige OrmTables.');
            }

            $orm = OrmTables::table(self::$table, array(
                'connection' => self::$connection,
                'timestamps' => false
            ));

            $orm->orderBy('id', 'DESC');

            if (isset($filters['event']) && trim((string) $filters['event']) !== '') {
                $orm->where('event', trim((string) $filters['event']));
            }

            if (isset($filters['category']) && trim((string) $filters['category']) !== '') {
                $orm->where('category', trim((string) $filters['category']));
            }

            if (isset($filters['status']) && trim((string) $filters['status']) !== '') {
                $orm->where('status', trim((string) $filters['status']));
            }

            if (isset($filters['level']) && trim((string) $filters['level']) !== '') {
                $orm->where('level', trim((string) $filters['level']));
            }

            if (isset($filters['entity_type']) && trim((string) $filters['entity_type']) !== '') {
                $orm->where('entity_type', trim((string) $filters['entity_type']));
            }

            if (isset($filters['entity_id']) && trim((string) $filters['entity_id']) !== '') {
                $orm->where('entity_id', trim((string) $filters['entity_id']));
            }

            if (isset($filters['user_id']) && (int) $filters['user_id'] > 0) {
                $orm->where('user_id', (int) $filters['user_id']);
            }

            if (isset($filters['request_id']) && trim((string) $filters['request_id']) !== '') {
                $orm->where('request_id', trim((string) $filters['request_id']));
            }

            if (isset($filters['date_start']) && trim((string) $filters['date_start']) !== '') {
                $orm->where('created_at', '>=', trim((string) $filters['date_start']));
            }

            if (isset($filters['date_end']) && trim((string) $filters['date_end']) !== '') {
                $orm->where('created_at', '<=', trim((string) $filters['date_end']));
            }

            if (isset($filters['search']) && trim((string) $filters['search']) !== '') {
                $search = trim((string) $filters['search']);
                $orm->whereGroup(function ($q) use ($search) {
                    $q->whereLike('description', $search)
                      ->orWhereLike('event', $search)
                      ->orWhereLike('entity_id', $search)
                      ->orWhereLike('user_name', $search)
                      ->orWhereLike('user_username', $search);
                });
            }

            return $orm->limit($limit)->offset($offset)->get();
        } catch (Throwable $erro) {
            self::registrarErroInterno(__METHOD__, $erro);

            return array();
        }
    }

    /**
     * Conta registros de auditoria.
     *
     * Filtros aceitos: 'event', 'category', 'status', 'entity_type', 'entity_id', 'user_id' (os demais filtros de list() são ignorados aqui).
     *
     * @param array<string, mixed> $filters Filtros (veja acima).
     * @return int Total; 0 em erro (não lança).
     */
    public static function count(array $filters = array())
    {
        try {
            if (!self::loadHelper('OrmTables')) {
                throw new RuntimeException('AuditHelper exige OrmTables.');
            }

            $orm = OrmTables::table(self::$table, array(
                'connection' => self::$connection,
                'timestamps' => false
            ));

            if (isset($filters['event']) && trim((string) $filters['event']) !== '') {
                $orm->where('event', trim((string) $filters['event']));
            }

            if (isset($filters['category']) && trim((string) $filters['category']) !== '') {
                $orm->where('category', trim((string) $filters['category']));
            }

            if (isset($filters['status']) && trim((string) $filters['status']) !== '') {
                $orm->where('status', trim((string) $filters['status']));
            }

            if (isset($filters['entity_type']) && trim((string) $filters['entity_type']) !== '') {
                $orm->where('entity_type', trim((string) $filters['entity_type']));
            }

            if (isset($filters['entity_id']) && trim((string) $filters['entity_id']) !== '') {
                $orm->where('entity_id', trim((string) $filters['entity_id']));
            }

            if (isset($filters['user_id']) && (int) $filters['user_id'] > 0) {
                $orm->where('user_id', (int) $filters['user_id']);
            }

            return $orm->count();
        } catch (Throwable $erro) {
            self::registrarErroInterno(__METHOD__, $erro);

            return 0;
        }
    }

    /**
     * Apaga registros de auditoria anteriores a uma data (exclusão definitiva, em lote).
     *
     * Apaga os mais antigos primeiro, até $limit registros por chamada; repita para limpar tudo.
     *
     * @param string $dateBefore Data/hora limite em formato SQL (created_at < data).
     * @param int $limit Máximo de registros apagados (1 a 10000).
     * @return int Quantidade apagada; 0 se nada foi apagado, a data for vazia ou ocorrer erro (não lança).
     */
    public static function purge($dateBefore, $limit = 1000)
    {
        try {
            $dateBefore = trim((string) $dateBefore);
            $limit = min(10000, max(1, (int) $limit));

            if ($dateBefore === '') {
                throw new InvalidArgumentException('A data limite para limpeza é obrigatória.');
            }

            if (!self::loadHelper('OrmTables')) {
                throw new RuntimeException('AuditHelper exige OrmTables.');
            }

            $orm = OrmTables::table(self::$table, array(
                'connection' => self::$connection,
                'timestamps' => false
            ));

            $ids = $orm->where('created_at', '<', $dateBefore)
                ->orderBy('id', 'ASC')
                ->limit($limit)
                ->pluck('id');

            if (empty($ids)) {
                return 0;
            }

            $ids = array_map('intval', $ids);

            $deleter = OrmTables::table(self::$table, array(
                'connection' => self::$connection,
                'timestamps' => false
            ));

            return (int) $deleter->whereIn('id', $ids)->deleteWhere();
        } catch (Throwable $erro) {
            self::registrarErroInterno(__METHOD__, $erro);

            return 0;
        }
    }
}