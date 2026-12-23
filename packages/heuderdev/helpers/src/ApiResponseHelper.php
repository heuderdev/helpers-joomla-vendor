<?php

defined('_JEXEC') or die;

/**
 * Respostas padronizadas para JSON e páginas HTML: status HTTP correto, erros por campo e formato fixo.
 *
 * Em requisição JSON (format=json, XMLHttpRequest, Accept ou corpo JSON) envia o JSON e encerra a aplicação.
 * Em requisição de página enfileira a mensagem do Joomla e redireciona se houver URL. Os métodos de resposta
 * devolvem o array enviado apenas quando a aplicação não é encerrada.
 *
 * @see docs/api-response-helper.html
 */
class ApiResponseHelper
{
    /**
     * @var string Valor de status "sucesso" no campo status da resposta.
     */
    const STATUS_SUCCESS = 'sucesso';

    /**
     * @var string Valor de status "erro" no campo status da resposta.
     */
    const STATUS_ERROR = 'erro';

    /**
     * @var string Valor de status "aviso" no campo status da resposta.
     */
    const STATUS_WARNING = 'aviso';

    /**
     * @var string Valor de status "info" no campo status da resposta.
     */
    const STATUS_INFO = 'info';

    /**
     * @var int Código HTTP 200.
     */
    const HTTP_OK = 200;

    /**
     * @var int Código HTTP 201.
     */
    const HTTP_CREATED = 201;

    /**
     * @var int Código HTTP 204.
     */
    const HTTP_NO_CONTENT = 204;

    /**
     * @var int Código HTTP 400.
     */
    const HTTP_BAD_REQUEST = 400;

    /**
     * @var int Código HTTP 401.
     */
    const HTTP_UNAUTHORIZED = 401;

    /**
     * @var int Código HTTP 403.
     */
    const HTTP_FORBIDDEN = 403;

    /**
     * @var int Código HTTP 404.
     */
    const HTTP_NOT_FOUND = 404;

    /**
     * @var int Código HTTP 405.
     */
    const HTTP_METHOD_NOT_ALLOWED = 405;

    /**
     * @var int Código HTTP 409.
     */
    const HTTP_CONFLICT = 409;

    /**
     * @var int Código HTTP 422.
     */
    const HTTP_UNPROCESSABLE_ENTITY = 422;

    /**
     * @var int Código HTTP 429.
     */
    const HTTP_TOO_MANY_REQUESTS = 429;

    /**
     * @var int Código HTTP 500.
     */
    const HTTP_INTERNAL_SERVER_ERROR = 500;

    /**
     * @var int Código HTTP 503.
     */
    const HTTP_SERVICE_UNAVAILABLE = 503;

    private static $defaultRedirect = null;

    private static $closeApplication = true;

    private static $logErrors = true;

    private static $logCategory = 'api_response';

    private static function app()
    {
        return JFactory::getApplication();
    }

    /*
     * Joomla 4+: getInput(). O acesso direto a $app->input está obsoleto
     * e deve deixar de existir; no Joomla 3 é a única forma.
     */
    private static function input()
    {
        $app = self::app();

        return method_exists($app, 'getInput')
            ? $app->getInput()
            : $app->input;
    }

    private static function isJsonRequest()
    {
        try {
            $format = strtolower(
                trim(
                    (string) self::input()->getCmd(
                        'format',
                        ''
                    )
                )
            );

            if ($format === 'json') {
                return true;
            }

            $requestedWith = isset($_SERVER['HTTP_X_REQUESTED_WITH'])
                ? strtolower(
                    trim(
                        (string) $_SERVER['HTTP_X_REQUESTED_WITH']
                    )
                )
                : '';

            if ($requestedWith === 'xmlhttprequest') {
                return true;
            }

            $accept = isset($_SERVER['HTTP_ACCEPT'])
                ? strtolower(
                    (string) $_SERVER['HTTP_ACCEPT']
                )
                : '';

            if (strpos($accept, 'application/json') !== false) {
                return true;
            }

            /*
             * fetch()/axios enviando JSON: o Accept padrão do fetch aceita
             * qualquer tipo e não há X-Requested-With, mas quem envia
             * JSON espera JSON de volta.
             */
            $contentType = isset($_SERVER['CONTENT_TYPE'])
                ? (string) $_SERVER['CONTENT_TYPE']
                : (isset($_SERVER['HTTP_CONTENT_TYPE']) ? (string) $_SERVER['HTTP_CONTENT_TYPE'] : '');

            return stripos($contentType, 'application/json') !== false;
        } catch (Throwable $error) {
            return false;
        }
    }

    private static function getRequestId()
    {
        try {
            if (class_exists('LogHelper')) {
                return LogHelper::getRequestId();
            }

            if (function_exists('random_bytes')) {
                return bin2hex(random_bytes(16));
            }

            return sha1(
                uniqid('', true) .
                mt_rand()
            );
        } catch (Throwable $error) {
            return sha1(
                uniqid('', true) .
                mt_rand()
            );
        }
    }

    private static function normalizeErrors($errors)
    {
        if ($errors === null) {
            return array();
        }

        if (is_string($errors)) {
            return array(
                '_general' => array(
                    $errors
                )
            );
        }

        if (!is_array($errors)) {
            return array(
                '_general' => array(
                    'Dados de erro inválidos.'
                )
            );
        }

        $normalized = array();

        // Lista simples: array('msg 1', 'msg 2') → '_general'.
        if (!empty($errors) && array_keys($errors) === range(0, count($errors) - 1)) {
            $scalars = true;

            foreach ($errors as $message) {
                if (!is_scalar($message)) {
                    $scalars = false;
                    break;
                }
            }

            if ($scalars) {
                $errors = array('_general' => $errors);
            }
        }

        foreach ($errors as $field => $messages) {
            if (!is_array($messages)) {
                $messages = array($messages);
            }

            $normalized[$field] = array();

            foreach ($messages as $message) {
                if (
                    $message === null ||
                    $message === ''
                ) {
                    continue;
                }

                $normalized[$field][] = (string) $message;
            }

            if (empty($normalized[$field])) {
                unset($normalized[$field]);
            }
        }

        return $normalized;
    }

    private static function firstError(array $errors, $default = '')
    {
        foreach ($errors as $messages) {
            if (is_array($messages) && !empty($messages)) {
                return (string) reset($messages);
            }
        }

        return (string) $default;
    }

    /*
     * Mascara dados sensíveis e reduz textos longos. Só para o LOG: a
     * sanitização do LogHelper converte os valores em texto, mascara
     * chaves com "token", "session"... e corta textos longos, o que
     * corromperia a resposta enviada ao cliente.
     */
    private static function sanitizeForLog($data)
    {
        if ($data === null) {
            return null;
        }

        if (class_exists('LogHelper')) {
            return LogHelper::sanitize($data);
        }

        return $data;
    }

    private static function logError($message, array $context = array())
    {
        if (!self::$logErrors) {
            return;
        }

        try {
            if (class_exists('LogHelper')) {
                LogHelper::error(
                    $message,
                    self::$logCategory,
                    $context
                );

                return;
            }

            JLog::add(
                $message,
                JLog::ERROR,
                self::$logCategory
            );
        } catch (Throwable $error) {
        }
    }

    private static function setHttpStatus($statusCode)
    {
        $statusCode = (int) $statusCode;

        if ($statusCode < 100 || $statusCode > 599) {
            return;
        }

        try {
            self::app()->setHeader(
                'Status',
                (string) $statusCode,
                true
            );

            http_response_code($statusCode);
        } catch (Throwable $error) {
        }
    }

    private static function buildPayload($success, $status, $message, $data = null, array $errors = array(), array $meta = array())
    {
        $payload = array(
            'success' => (bool) $success,
            'status' => (string) $status,
            'mensagem' => (string) $message,
            'data' => $data,
            'errors' => self::normalizeErrors($errors),
            'request_id' => self::getRequestId()
        );

        if (!empty($meta)) {
            $payload['meta'] = $meta;
        }

        return $payload;
    }

    private static function enqueueMessage($message, $type)
    {
        if (trim((string) $message) === '') {
            return;
        }

        try {
            self::app()->enqueueMessage(
                $message,
                $type
            );
        } catch (Throwable $error) {
            self::logError(
                'Não foi possível adicionar mensagem à fila do Joomla.',
                array(
                    'erro' => $error->getMessage()
                )
            );
        }
    }

    private static function encodeJson(array $payload)
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

        // PHP 7.2+: texto com UTF-8 inválido vira "\ufffd" em vez de derrubar tudo.
        if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
            $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
        }

        return json_encode($payload, $flags);
    }

    private static function setHeader($name, $value)
    {
        try {
            self::app()->setHeader($name, (string) $value, true);
        } catch (Throwable $error) {
        }
    }

    /*
     * Envia os cabeçalhos registrados no Joomla. Necessário quando a
     * aplicação é encerrada logo depois: $app->close() é só um exit, e o
     * Joomla só envia os cabeçalhos ao montar a página.
     */
    private static function sendHeaders(array $headers)
    {
        if (headers_sent()) {
            return;
        }

        try {
            self::app()->sendHeaders();

            return;
        } catch (Throwable $error) {
        }

        foreach ($headers as $name => $value) {
            header($name . ': ' . $value, true);
        }
    }

    private static function outputJson(array $payload, $statusCode = self::HTTP_OK, $close = null, array $headers = array())
    {
        if ($close === null) {
            $close = self::$closeApplication;
        }

        $json = self::encodeJson($payload);

        if ($json === false) {
            self::logError(
                'Não foi possível converter a resposta para JSON.',
                array(
                    'erro' => json_last_error_msg(),
                    'http_status' => $statusCode
                )
            );

            $statusCode = self::HTTP_INTERNAL_SERVER_ERROR;
            $payload = self::buildPayload(
                false,
                self::STATUS_ERROR,
                'Não foi possível gerar a resposta.',
                null,
                array(),
                array()
            );
            $json = self::encodeJson($payload);
        }

        $headers = array_merge(
            array(
                'Content-Type' => 'application/json; charset=utf-8',
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
                'X-Request-Id' => $payload['request_id']
            ),
            $headers
        );

        self::setHttpStatus($statusCode);

        foreach ($headers as $name => $value) {
            self::setHeader($name, $value);
        }

        if ($close) {
            /*
             * Descarta o que já foi impresso (avisos do PHP, espaços,
             * HTML do componente): misturado ao JSON, impediria o
             * JavaScript de ler a resposta.
             */
            while (ob_get_level() > 0 && @ob_end_clean()) {
            }

            self::sendHeaders($headers);
        }

        echo $json;

        if ($close) {
            self::app()->close();
        }

        return $payload;
    }

    /*
     * Só redireciona para URLs do próprio site, a menos que
     * $allowExternal seja true: evita "open redirect" quando a URL vem
     * da requisição (parâmetro "return", por exemplo).
     */
    private static function redirect($url, $allowExternal = false)
    {
        $url = trim((string) $url);

        if ($url === '') {
            return false;
        }

        if (!$allowExternal && class_exists('JUri') && !JUri::isInternal($url)) {
            self::logError(
                'Redirecionamento para URL externa bloqueado.',
                array(
                    'url' => $url
                )
            );

            return false;
        }

        self::app()->redirect($url);

        return true;
    }

    private static function respond($success, $status, $message, $data = null, array $errors = array(), $httpStatus = self::HTTP_OK, array $options = array())
    {
        $errors = self::normalizeErrors($errors);

        if (
            !$success &&
            trim((string) $message) === ''
        ) {
            $message = self::firstError(
                $errors,
                'Não foi possível concluir a operação.'
            );
        }

        $payload = self::buildPayload(
            $success,
            $status,
            $message,
            $data,
            $errors,
            isset($options['meta']) && is_array($options['meta'])
                ? $options['meta']
                : array()
        );

        if (!$success && !empty($options['log'])) {
            self::logError(
                $message,
                array(
                    'http_status' => $httpStatus,
                    'errors' => $errors,
                    'data' => self::sanitizeForLog($data)
                )
            );
        }

        $expectsJson = isset($options['json'])
            ? (bool) $options['json']
            : self::isJsonRequest();

        if ($expectsJson) {
            return self::outputJson(
                $payload,
                $httpStatus,
                isset($options['close'])
                    ? (bool) $options['close']
                    : null,
                isset($options['headers']) && is_array($options['headers'])
                    ? $options['headers']
                    : array()
            );
        }

        $messageType = $success
            ? 'message'
            : 'error';

        if ($status === self::STATUS_WARNING) {
            $messageType = 'warning';
        }

        if ($status === self::STATUS_INFO) {
            $messageType = 'notice';
        }

        self::enqueueMessage(
            $message,
            $messageType
        );

        // 'redirect' => false desliga o redirecionamento padrão.
        $redirect = array_key_exists('redirect', $options)
            ? $options['redirect']
            : self::$defaultRedirect;

        if (!empty($redirect)) {
            self::redirect(
                $redirect,
                !empty($options['allow_external_redirect'])
            );
        }

        return $payload;
    }

    /**
     * Define a URL para onde as respostas HTML (não JSON) redirecionam depois de registrar a mensagem.
     *
     * Pode ser trocada por resposta com a opção 'redirect'. Vazio desliga o redirecionamento padrão.
     *
     * @param string $url URL do próprio site (URL externa é bloqueada, salvo 'allow_external_redirect').
     * @return void
     */
    public static function setDefaultRedirect($url)
    {
        $url = trim((string) $url);

        self::$defaultRedirect = $url === '' ? null : $url;
    }

    /**
     * Define se a aplicação é encerrada depois de enviar uma resposta JSON (padrão: true).
     *
     * @param bool $close false para continuar a execução depois de responder.
     * @return void
     */
    public static function setCloseApplication($close)
    {
        self::$closeApplication = (bool) $close;
    }

    /**
     * Liga ou desliga o registro em log dos erros enviados pelo helper (padrão: ligado).
     *
     * @param bool $logErrors
     * @return void
     */
    public static function setLogErrors($logErrors)
    {
        self::$logErrors = (bool) $logErrors;
    }

    /**
     * Troca a categoria usada nos logs do helper (padrão: 'api_response').
     *
     * Valor vazio é ignorado.
     *
     * @param string $category
     * @return void
     */
    public static function setLogCategory($category)
    {
        $category = trim((string) $category);

        if ($category !== '') {
            self::$logCategory = $category;
        }
    }

    /**
     * Informa se a requisição atual espera JSON.
     *
     * Verdadeiro com format=json, X-Requested-With: XMLHttpRequest, Accept com application/json ou corpo enviado como JSON.
     *
     * @return bool
     */
    public static function isJson()
    {
        return self::isJsonRequest();
    }

    /**
     * Sucesso genérico (HTTP 200, status 'sucesso').
     *
     * Opções ($options): 'http_status' (int), 'json' (bool, força JSON ou HTML em vez de detectar), 'close' (bool, encerra a
     * aplicação após o JSON; padrão de setCloseApplication()), 'headers' (array<string, string>), 'meta' (array<string, mixed>),
     * 'redirect' (string|false, só em resposta HTML), 'allow_external_redirect' (bool), 'log' (bool, só em erros).
     * Em requisição JSON envia a resposta e encerra a aplicação ($app->close()), salvo 'close' => false ou
     * setCloseApplication(false); nesses casos, e em resposta HTML sem redirecionamento, devolve o array da resposta.
     *
     * @param string               $message Mensagem para o usuário.
     * @param mixed                $data    Dados da resposta (array, objeto, lista, valor).
     * @param array<string, mixed> $options Opções da resposta (veja abaixo).
     * @return array{success: bool, status: string, mensagem: string, data: mixed, errors: array<string, string[]>, request_id: string, meta?: array<string, mixed>}
     *
     * @example return ApiResponseHelper::success('Produto salvo.', $produto);
     */
    public static function success($message = 'Operação realizada com sucesso.', $data = null, array $options = array())
    {
        return self::respond(
            true,
            self::STATUS_SUCCESS,
            $message,
            $data,
            array(),
            isset($options['http_status'])
                ? (int) $options['http_status']
                : self::HTTP_OK,
            $options
        );
    }

    /**
     * Sucesso de criação (HTTP 201).
     *
     * Em requisição JSON envia a resposta e encerra a aplicação ($app->close()), salvo 'close' => false ou
     * setCloseApplication(false); nesses casos, e em resposta HTML sem redirecionamento, devolve o array da resposta.
     *
     * @param string               $message Mensagem para o usuário.
     * @param mixed                $data    Dados da resposta.
     * @param array<string, mixed> $options Mesmas opções de success(); 'http_status' é forçado a 201.
     * @return array{success: bool, status: string, mensagem: string, data: mixed, errors: array<string, string[]>, request_id: string, meta?: array<string, mixed>}
     *
     * @example return ApiResponseHelper::created('Pedido criado.', $pedido);
     */
    public static function created($message = 'Registro criado com sucesso.', $data = null, array $options = array())
    {
        $options['http_status'] = self::HTTP_CREATED;

        return self::success(
            $message,
            $data,
            $options
        );
    }

    /**
     * Sucesso de atualização (HTTP 200).
     *
     * Em requisição JSON envia a resposta e encerra a aplicação ($app->close()), salvo 'close' => false ou
     * setCloseApplication(false); nesses casos, e em resposta HTML sem redirecionamento, devolve o array da resposta.
     *
     * @param string               $message Mensagem para o usuário.
     * @param mixed                $data    Dados da resposta.
     * @param array<string, mixed> $options Mesmas opções de success().
     * @return array{success: bool, status: string, mensagem: string, data: mixed, errors: array<string, string[]>, request_id: string, meta?: array<string, mixed>}
     */
    public static function updated($message = 'Registro atualizado com sucesso.', $data = null, array $options = array())
    {
        return self::success(
            $message,
            $data,
            $options
        );
    }

    /**
     * Sucesso de exclusão (HTTP 200).
     *
     * Em requisição JSON envia a resposta e encerra a aplicação ($app->close()), salvo 'close' => false ou
     * setCloseApplication(false); nesses casos, e em resposta HTML sem redirecionamento, devolve o array da resposta.
     *
     * @param string               $message Mensagem para o usuário.
     * @param mixed                $data    Dados da resposta.
     * @param array<string, mixed> $options Mesmas opções de success().
     * @return array{success: bool, status: string, mensagem: string, data: mixed, errors: array<string, string[]>, request_id: string, meta?: array<string, mixed>}
     */
    public static function deleted($message = 'Registro excluído com sucesso.', $data = null, array $options = array())
    {
        return self::success(
            $message,
            $data,
            $options
        );
    }

    /**
     * Resposta informativa: success true, status 'info' (mensagem do tipo notice em HTML).
     *
     * Em requisição JSON envia a resposta e encerra a aplicação ($app->close()), salvo 'close' => false ou
     * setCloseApplication(false); nesses casos, e em resposta HTML sem redirecionamento, devolve o array da resposta.
     *
     * @param string               $message Mensagem para o usuário.
     * @param mixed                $data    Dados da resposta.
     * @param array<string, mixed> $options Mesmas opções de success().
     * @return array{success: bool, status: string, mensagem: string, data: mixed, errors: array<string, string[]>, request_id: string, meta?: array<string, mixed>}
     */
    public static function info($message, $data = null, array $options = array())
    {
        return self::respond(
            true,
            self::STATUS_INFO,
            $message,
            $data,
            array(),
            isset($options['http_status'])
                ? (int) $options['http_status']
                : self::HTTP_OK,
            $options
        );
    }

    /**
     * Operação concluída com aviso: success true, status 'aviso' (mensagem do tipo warning em HTML).
     *
     * Em requisição JSON envia a resposta e encerra a aplicação ($app->close()), salvo 'close' => false ou
     * setCloseApplication(false); nesses casos, e em resposta HTML sem redirecionamento, devolve o array da resposta.
     *
     * @param string               $message Mensagem para o usuário.
     * @param mixed                $data    Dados da resposta.
     * @param array<string, mixed> $options Mesmas opções de success().
     * @return array{success: bool, status: string, mensagem: string, data: mixed, errors: array<string, string[]>, request_id: string, meta?: array<string, mixed>}
     */
    public static function warning($message, $data = null, array $options = array())
    {
        return self::respond(
            true,
            self::STATUS_WARNING,
            $message,
            $data,
            array(),
            isset($options['http_status'])
                ? (int) $options['http_status']
                : self::HTTP_OK,
            $options
        );
    }

    /**
     * Resposta de erro (HTTP 400 por padrão, success false, status 'erro'), registrada em log por padrão.
     *
     * Em requisição JSON envia a resposta e encerra a aplicação ($app->close()), salvo 'close' => false ou
     * setCloseApplication(false); nesses casos, e em resposta HTML sem redirecionamento, devolve o array da resposta.
     *
     * @param string               $message Mensagem; se vazia usa o primeiro erro de $errors.
     * @param mixed                $data    Dados extras da resposta.
     * @param mixed                $errors  Erros por campo: array<string, string|string[]>, lista de textos (vira '_general') ou string.
     * @param array<string, mixed> $options Mesmas opções de success(); 'log' => false desliga o log deste erro.
     * @return array{success: bool, status: string, mensagem: string, data: mixed, errors: array<string, string[]>, request_id: string, meta?: array<string, mixed>}
     *
     * @example return ApiResponseHelper::error('Falha ao salvar.', null, array('email' => 'Inválido'));
     */
    public static function error($message = 'Não foi possível concluir a operação.', $data = null, array $errors = array(), array $options = array())
    {
        $options['log'] = isset($options['log'])
            ? (bool) $options['log']
            : true;

        return self::respond(
            false,
            self::STATUS_ERROR,
            $message,
            $data,
            $errors,
            isset($options['http_status'])
                ? (int) $options['http_status']
                : self::HTTP_BAD_REQUEST,
            $options
        );
    }

    /**
     * Erro de validação (HTTP 422 por padrão, sem log por padrão).
     *
     * Em requisição JSON envia a resposta e encerra a aplicação ($app->close()), salvo 'close' => false ou
     * setCloseApplication(false); nesses casos, e em resposta HTML sem redirecionamento, devolve o array da resposta.
     *
     * @param array<string, mixed> $errors  Erros por campo (campo => mensagem ou lista de mensagens).
     * @param string               $message Mensagem geral.
     * @param array<string, mixed> $options Mesmas opções de success(); 'log' => true liga o log.
     * @return array{success: bool, status: string, mensagem: string, data: mixed, errors: array<string, string[]>, request_id: string, meta?: array<string, mixed>}
     *
     * @example return ApiResponseHelper::validationError($validacao['errors']);
     */
    public static function validationError(
    array $errors,
    $message = 'Corrija os campos informados.',
    array $options = array()
    ) {
        $httpStatus = isset($options['http_status'])
            ? (int) $options['http_status']
            : self::HTTP_UNPROCESSABLE_ENTITY;

        $options['http_status'] = $httpStatus;

        $options['log'] = isset($options['log'])
            ? (bool) $options['log']
            : false;

        return self::respond(
            false,
            self::STATUS_ERROR,
            $message,
            null,
            $errors,
            $httpStatus,
            $options
        );
    }

    /**
     * Erro HTTP 400.
     *
     * Em requisição JSON envia a resposta e encerra a aplicação ($app->close()), salvo 'close' => false ou
     * setCloseApplication(false); nesses casos, e em resposta HTML sem redirecionamento, devolve o array da resposta.
     *
     * @param string               $message Mensagem para o usuário.
     * @param mixed                $data    Dados extras da resposta.
     * @param array<string, mixed> $options Mesmas opções de error().
     * @return array{success: bool, status: string, mensagem: string, data: mixed, errors: array<string, string[]>, request_id: string, meta?: array<string, mixed>}
     */
    public static function badRequest($message = 'Requisição inválida.', $data = null, array $options = array())
    {
        $options['http_status'] = self::HTTP_BAD_REQUEST;

        return self::error(
            $message,
            $data,
            array(),
            $options
        );
    }

    /**
     * Erro HTTP 401 (não autenticado).
     *
     * Em requisição JSON envia a resposta e encerra a aplicação ($app->close()), salvo 'close' => false ou
     * setCloseApplication(false); nesses casos, e em resposta HTML sem redirecionamento, devolve o array da resposta.
     *
     * @param string               $message Mensagem para o usuário.
     * @param array<string, mixed> $options Mesmas opções de error().
     * @return array{success: bool, status: string, mensagem: string, data: mixed, errors: array<string, string[]>, request_id: string, meta?: array<string, mixed>}
     */
    public static function unauthorized($message = 'Usuário não autenticado.', array $options = array())
    {
        $options['http_status'] = self::HTTP_UNAUTHORIZED;

        return self::error(
            $message,
            null,
            array(),
            $options
        );
    }

    /**
     * Erro HTTP 403 (sem permissão).
     *
     * Em requisição JSON envia a resposta e encerra a aplicação ($app->close()), salvo 'close' => false ou
     * setCloseApplication(false); nesses casos, e em resposta HTML sem redirecionamento, devolve o array da resposta.
     *
     * @param string               $message Mensagem para o usuário.
     * @param array<string, mixed> $options Mesmas opções de error().
     * @return array{success: bool, status: string, mensagem: string, data: mixed, errors: array<string, string[]>, request_id: string, meta?: array<string, mixed>}
     */
    public static function forbidden($message = 'Você não possui permissão para esta operação.', array $options = array())
    {
        $options['http_status'] = self::HTTP_FORBIDDEN;

        return self::error(
            $message,
            null,
            array(),
            $options
        );
    }

    /**
     * Erro HTTP 404 (não encontrado).
     *
     * Em requisição JSON envia a resposta e encerra a aplicação ($app->close()), salvo 'close' => false ou
     * setCloseApplication(false); nesses casos, e em resposta HTML sem redirecionamento, devolve o array da resposta.
     *
     * @param string               $message Mensagem para o usuário.
     * @param array<string, mixed> $options Mesmas opções de error().
     * @return array{success: bool, status: string, mensagem: string, data: mixed, errors: array<string, string[]>, request_id: string, meta?: array<string, mixed>}
     */
    public static function notFound($message = 'Registro não encontrado.', array $options = array())
    {
        $options['http_status'] = self::HTTP_NOT_FOUND;

        return self::error(
            $message,
            null,
            array(),
            $options
        );
    }

    /**
     * Erro HTTP 405 (método não permitido).
     *
     * Em requisição JSON envia a resposta e encerra a aplicação ($app->close()), salvo 'close' => false ou
     * setCloseApplication(false); nesses casos, e em resposta HTML sem redirecionamento, devolve o array da resposta.
     *
     * @param string               $message Mensagem para o usuário.
     * @param array<string, mixed> $options Mesmas opções de error().
     * @return array{success: bool, status: string, mensagem: string, data: mixed, errors: array<string, string[]>, request_id: string, meta?: array<string, mixed>}
     */
    public static function methodNotAllowed($message = 'Método de requisição não permitido.', array $options = array())
    {
        $options['http_status'] = self::HTTP_METHOD_NOT_ALLOWED;

        return self::error(
            $message,
            null,
            array(),
            $options
        );
    }

    /**
     * Erro HTTP 409.
     *
     * Em requisição JSON envia a resposta e encerra a aplicação ($app->close()), salvo 'close' => false ou
     * setCloseApplication(false); nesses casos, e em resposta HTML sem redirecionamento, devolve o array da resposta.
     *
     * @param string               $message Mensagem para o usuário.
     * @param mixed                $data    Dados extras da resposta.
     * @param array<string, mixed> $options Mesmas opções de error().
     * @return array{success: bool, status: string, mensagem: string, data: mixed, errors: array<string, string[]>, request_id: string, meta?: array<string, mixed>}
     */
    public static function conflict($message = 'A operação não pode ser concluída devido a um conflito de dados.', $data = null, array $options = array())
    {
        $options['http_status'] = self::HTTP_CONFLICT;

        return self::error(
            $message,
            $data,
            array(),
            $options
        );
    }

    /**
     * Erro HTTP 429 (muitas requisições).
     *
     * Em requisição JSON envia a resposta e encerra a aplicação ($app->close()), salvo 'close' => false ou
     * setCloseApplication(false); nesses casos, e em resposta HTML sem redirecionamento, devolve o array da resposta.
     *
     * @param string               $message Mensagem para o usuário.
     * @param array<string, mixed> $options Mesmas opções de error(); 'retry_after' (int, segundos) envia o cabeçalho Retry-After.
     * @return array{success: bool, status: string, mensagem: string, data: mixed, errors: array<string, string[]>, request_id: string, meta?: array<string, mixed>}
     */
    public static function tooManyRequests($message = 'Muitas tentativas. Aguarde alguns instantes e tente novamente.', array $options = array())
    {
        $options['http_status'] = self::HTTP_TOO_MANY_REQUESTS;

        if (isset($options['retry_after']) && (int) $options['retry_after'] > 0) {
            $options['headers'] = array_merge(
                isset($options['headers']) ? (array) $options['headers'] : array(),
                array('Retry-After' => (string) (int) $options['retry_after'])
            );
        }

        return self::error(
            $message,
            null,
            array(),
            $options
        );
    }

    /**
     * Erro HTTP 503 (serviço indisponível).
     *
     * Em requisição JSON envia a resposta e encerra a aplicação ($app->close()), salvo 'close' => false ou
     * setCloseApplication(false); nesses casos, e em resposta HTML sem redirecionamento, devolve o array da resposta.
     *
     * @param string               $message Mensagem para o usuário.
     * @param array<string, mixed> $options Mesmas opções de error().
     * @return array{success: bool, status: string, mensagem: string, data: mixed, errors: array<string, string[]>, request_id: string, meta?: array<string, mixed>}
     */
    public static function serviceUnavailable($message = 'Serviço temporariamente indisponível.', array $options = array())
    {
        $options['http_status'] = self::HTTP_SERVICE_UNAVAILABLE;

        return self::error(
            $message,
            null,
            array(),
            $options
        );
    }

    /**
     * Resposta de erro HTTP 500 para uma exceção: registra o erro completo no log e envia só a mensagem pública.
     *
     * Em requisição JSON envia a resposta e encerra a aplicação ($app->close()), salvo 'close' => false ou
     * setCloseApplication(false); nesses casos, e em resposta HTML sem redirecionamento, devolve o array da resposta.
     *
     * @param Throwable             $error         Exceção capturada.
     * @param string               $publicMessage Mensagem segura para o usuário.
     * @param array<string, mixed> $options       Mesmas opções de error(); 'log_category' (string) e 'context' (array) vão para o log. Com JDEBUG ligado a resposta traz meta.debug (tipo, mensagem, arquivo, linha).
     * @return array{success: bool, status: string, mensagem: string, data: mixed, errors: array<string, string[]>, request_id: string, meta?: array<string, mixed>}
     *
     * @example return ApiResponseHelper::exception($e);
     */
    public static function exception(Throwable $error, $publicMessage = 'Ocorreu um erro interno ao processar a solicitação.', array $options = array())
    {
        try {
            if (class_exists('LogHelper')) {
                LogHelper::exception(
                    $error,
                    isset($options['log_category'])
                        ? $options['log_category']
                        : self::$logCategory,
                    isset($options['context'])
                        ? (array) $options['context']
                        : array()
                );
            } else {
                JLog::add(
                    $error->getMessage() .
                    ' | Arquivo: ' .
                    $error->getFile() .
                    ' | Linha: ' .
                    $error->getLine(),
                    JLog::ERROR,
                    self::$logCategory
                );
            }
        } catch (Throwable $logError) {
        }

        $options['http_status'] = self::HTTP_INTERNAL_SERVER_ERROR;
        $options['log'] = false;

        // Com o debug do Joomla ligado (desenvolvimento), devolve os detalhes.
        if (defined('JDEBUG') && JDEBUG) {
            $options['meta'] = array_merge(
                isset($options['meta']) && is_array($options['meta']) ? $options['meta'] : array(),
                array(
                    'debug' => array(
                        'tipo' => get_class($error),
                        'mensagem' => $error->getMessage(),
                        'arquivo' => $error->getFile(),
                        'linha' => $error->getLine()
                    )
                )
            );
        }

        return self::error(
            $publicMessage,
            null,
            array(),
            $options
        );
    }

    /**
     * Resposta de listagem a partir do resultado de OrmBase::paginate().
     *
     * Os itens vão em 'data' e os números da paginação em 'meta.paginacao' (total, por_pagina, pagina_atual, total_paginas).
     * Em requisição JSON envia a resposta e encerra a aplicação ($app->close()), salvo 'close' => false ou
     * setCloseApplication(false); nesses casos, e em resposta HTML sem redirecionamento, devolve o array da resposta.
     *
     * @param array{itens?: mixed, total?: int, por_pagina?: int, pagina_atual?: int, total_paginas?: int} $result Resultado de paginate(); o objeto JPagination é descartado.
     * @param string               $message Mensagem para o usuário.
     * @param array<string, mixed> $options Mesmas opções de success().
     * @return array{success: bool, status: string, mensagem: string, data: mixed, errors: array<string, string[]>, request_id: string, meta?: array<string, mixed>}
     *
     * @example return ApiResponseHelper::paginated($resultado, 'Pedidos carregados.');
     */
    public static function paginated(array $result, $message = 'Registros carregados.', array $options = array())
    {
        $meta = isset($options['meta']) && is_array($options['meta'])
            ? $options['meta']
            : array();

        $meta['paginacao'] = array(
            'total' => isset($result['total']) ? (int) $result['total'] : 0,
            'por_pagina' => isset($result['por_pagina']) ? (int) $result['por_pagina'] : 0,
            'pagina_atual' => isset($result['pagina_atual']) ? (int) $result['pagina_atual'] : 1,
            'total_paginas' => isset($result['total_paginas']) ? (int) $result['total_paginas'] : 0
        );

        $options['meta'] = $meta;

        return self::success(
            $message,
            isset($result['itens']) ? $result['itens'] : array(),
            $options
        );
    }

    /**
     * Responde a partir do resultado de ValidationHelper: sucesso se 'valid' for true, senão erro 422.
     *
     * Em requisição JSON envia a resposta e encerra a aplicação ($app->close()), salvo 'close' => false ou
     * setCloseApplication(false); nesses casos, e em resposta HTML sem redirecionamento, devolve o array da resposta.
     *
     * @param array{valid?: bool, errors?: array<string, string[]>, first_error?: string|null} $validation Resultado da validação.
     * @param string               $message Mensagem de erro (substituída por first_error, se houver).
     * @param array<string, mixed> $options Opções de success() mais 'success_message' (string) e 'data' (mixed) usados no sucesso.
     * @return array{success: bool, status: string, mensagem: string, data: mixed, errors: array<string, string[]>, request_id: string, meta?: array<string, mixed>}
     *
     * @example return ApiResponseHelper::fromValidation(ValidationHelper::validate($dados, $regras));
     */
    public static function fromValidation(array $validation, $message = 'Corrija os campos informados.', array $options = array())
    {
        if (
            isset($validation['valid']) &&
            $validation['valid'] === true
        ) {
            return self::success(
                isset($options['success_message'])
                    ? $options['success_message']
                    : 'Dados válidos.',
                isset($options['data'])
                    ? $options['data']
                    : null,
                $options
            );
        }

        $errors = isset($validation['errors'])
            ? (array) $validation['errors']
            : array();

        if (
            isset($validation['first_error']) &&
            trim((string) $validation['first_error']) !== ''
        ) {
            $message = $validation['first_error'];
        }

        return self::validationError(
            $errors,
            $message,
            $options
        );
    }
}
