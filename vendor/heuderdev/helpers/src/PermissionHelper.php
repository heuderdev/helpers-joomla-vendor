<?php

defined('_JEXEC') or die;

/**
 * Permissões do Joomla (ACL): ações em assets, grupos, níveis de visualização, entidades, usuários permitidos,
 * token CSRF e os métodos require*() que negam a requisição (403/401) e registram log e auditoria.
 *
 * @see docs/permission-helper.html
 */
class PermissionHelper
{
    private static $defaultComponent = null;

    private static $logCategory = 'permission_helper';

    private static $logDirectory = null;

    private static $useApiResponse = true;

    private static $auditDenied = true;

    private static $logDenied = true;

    private static $entityResolvers = array();

    private static function app()
    {
        return JFactory::getApplication();
    }

    private static function log($message, array $context = array(), $level = 'warning')
    {
        try {
            // LogHelper expõe um método público por nível (warning(), error()...).
            if (class_exists('LogHelper') && method_exists('LogHelper', $level)) {
                LogHelper::$level(
                    $message,
                    self::$logCategory,
                    $context,
                    self::$logDirectory
                );

                return;
            }

            if (class_exists('JLog')) {
                $priority = ($level === 'error') ? JLog::ERROR : JLog::WARNING;
                JLog::add($message, $priority, self::$logCategory);
            }
        } catch (Throwable $error) {
        }
    }

    private static function normalizeComponent($component = null)
    {
        $component = trim((string) $component);

        if ($component === '') {
            $component = (string) self::getDefaultComponent();
        }

        if ($component === '' || !preg_match('/^com_[a-zA-Z0-9_]+$/', $component)) {
            throw new InvalidArgumentException(
                'Componente de permissão inválido ou não definido.'
            );
        }

        return $component;
    }

    private static function normalizeAction($action)
    {
        $action = trim((string) $action);

        if ($action === '') {
            throw new InvalidArgumentException(
                'Ação de permissão inválida.'
            );
        }

        if (!preg_match('/^[a-zA-Z0-9_.-]+$/', $action)) {
            throw new InvalidArgumentException(
                'Ação de permissão contém caracteres inválidos.'
            );
        }

        return $action;
    }

    private static function normalizeEntityType($entityType)
    {
        $entityType = trim((string) $entityType);

        if ($entityType === '') {
            throw new InvalidArgumentException(
                'Tipo de entidade inválido.'
            );
        }

        if (!preg_match('/^[a-zA-Z0-9_-]+$/', $entityType)) {
            throw new InvalidArgumentException(
                'Tipo de entidade contém caracteres inválidos.'
            );
        }

        return $entityType;
    }

    private static function normalizeEntityId($entityId)
    {
        if (
            $entityId === null ||
            $entityId === '' ||
            (is_numeric($entityId) && (int) $entityId <= 0)
        ) {
            throw new InvalidArgumentException(
                'ID de entidade inválido.'
            );
        }

        $entityId = trim((string) $entityId);

        if (!preg_match('/^[a-zA-Z0-9_-]+$/', $entityId)) {
            throw new InvalidArgumentException(
                'ID de entidade contém caracteres inválidos.'
            );
        }

        return $entityId;
    }

    private static function isJsonRequest()
    {
        try {
            if (class_exists('ApiResponseHelper') && method_exists('ApiResponseHelper', 'isJson')) {
                return ApiResponseHelper::isJson();
            }

            $format = strtolower(
                self::app()->input->getCmd('format', '')
            );

            if ($format === 'json') {
                return true;
            }

            $requestedWith = isset($_SERVER['HTTP_X_REQUESTED_WITH'])
                ? strtolower((string) $_SERVER['HTTP_X_REQUESTED_WITH'])
                : '';

            if ($requestedWith === 'xmlhttprequest') {
                return true;
            }

            $accept = isset($_SERVER['HTTP_ACCEPT'])
                ? strtolower((string) $_SERVER['HTTP_ACCEPT'])
                : '';

            return strpos($accept, 'application/json') !== false;
        } catch (Throwable $error) {
            return false;
        }
    }

    private static function deniedContext($action, $asset, $message, array $context = array())
    {
        $user = self::user();

        return array_merge(
            array(
                'action' => $action,
                'asset' => $asset,
                'message' => $message,
                'user_id' => self::isLoggedIn($user) ? (int) $user->id : null,
                'username' => self::isLoggedIn($user) ? (string) $user->username : null,
                'groups' => self::isLoggedIn($user) ? self::groups($user) : array(),
                'ip' => isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : null,
                'request_uri' => isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : null
            ),
            $context
        );
    }

    private static function registerDenied($action, $asset, $message, array $context = array())
    {
        $context = self::deniedContext($action, $asset, $message, $context);

        if (self::$logDenied) {
            self::log('Acesso negado: ' . $message, $context, 'warning');
        }

        if (self::$auditDenied && class_exists('AuditHelper')) {
            try {
                $eventConst = defined('AuditHelper::EVENT_SECURITY_DENIED')
                    ? AuditHelper::EVENT_SECURITY_DENIED
                    : 'SECURITY_DENIED';

                AuditHelper::securityDenied(
                    $eventConst,
                    array(
                        'category' => 'permissao',
                        'entity_type' => isset($context['entity_type']) ? $context['entity_type'] : null,
                        'entity_id' => isset($context['entity_id']) ? $context['entity_id'] : null,
                        'description' => $message,
                        'metadata' => $context
                    )
                );
            } catch (Throwable $error) {
                self::log(
                    'Falha ao registrar auditoria de acesso negado.',
                    array('erro' => $error->getMessage()),
                    'error'
                );
            }
        }
    }

    private static function respondDenied($httpStatus, $message, $redirect = null, array $context = array())
    {
        $isJson = self::isJsonRequest();

        if (self::$useApiResponse && class_exists('ApiResponseHelper')) {
            if ($httpStatus === 401 && method_exists('ApiResponseHelper', 'unauthorized')) {
                return ApiResponseHelper::unauthorized($message, array('redirect' => $redirect));
            }

            if (method_exists('ApiResponseHelper', 'forbidden')) {
                return ApiResponseHelper::forbidden($message, array('redirect' => $redirect));
            }
        }

        if ($isJson) {
            self::app()->setHeader('Content-Type', 'application/json; charset=utf-8', true);
            http_response_code((int) $httpStatus);

            echo json_encode(
                array(
                    'success' => false,
                    'status' => 'erro',
                    // Sem o contexto: ele tem usuário, grupos e IP, que não devem ir ao navegador.
                    'mensagem' => $message
                ),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );

            self::app()->close();
        }

        self::app()->enqueueMessage($message, 'error');

        if ($redirect !== null && trim((string) $redirect) !== '') {
            self::app()->redirect($redirect);
        }

        return false;
    }

    /**
     * Define o componente usado quando um método não recebe um.
     *
     * @param string $component Nome do componente. Ex.: 'com_pedidos'.
     * @return void
     * @throws InvalidArgumentException Se não começar com 'com_'.
     */
    public static function setDefaultComponent($component)
    {
        $component = trim((string) $component);

        if (!preg_match('/^com_[a-zA-Z0-9_]+$/', $component)) {
            throw new InvalidArgumentException('Componente padrão inválido.');
        }

        self::$defaultComponent = $component;
    }

    /**
     * Componente padrão: o definido por setDefaultComponent(), o 'option' da requisição ou 'com_content'.
     *
     * @return string
     */
    public static function getDefaultComponent()
    {
        if (self::$defaultComponent !== null) {
            return self::$defaultComponent;
        }

        try {
            $input = self::app()->input;
            $option = $input ? $input->getCmd('option', '') : '';

            if ($option !== '' && preg_match('/^com_[a-zA-Z0-9_]+$/', $option)) {
                return $option;
            }
        } catch (Throwable $e) {
        }

        return 'com_content';
    }

    /**
     * Define a categoria dos logs de negação (padrão 'permission_helper').
     *
     * @param string $category Categoria do log.
     * @return void
     */
    public static function setLogCategory($category)
    {
        self::$logCategory = trim((string) $category);
    }

    /**
     * Define a pasta dos logs de negação (usada pelo LogHelper).
     *
     * @param string $directory Caminho da pasta.
     * @return void
     */
    public static function setLogDirectory($directory)
    {
        self::$logDirectory = trim((string) $directory);
    }

    /**
     * Liga/desliga o uso do ApiResponseHelper para responder negações (padrão true).
     *
     * @param bool $useApiResponse true usa o ApiResponseHelper se existir.
     * @return void
     */
    public static function setUseApiResponse($useApiResponse)
    {
        self::$useApiResponse = (bool) $useApiResponse;
    }

    /**
     * Liga/desliga o registro das negações no AuditHelper (padrão true).
     *
     * @param bool $auditDenied true registra a auditoria.
     * @return void
     */
    public static function setAuditDenied($auditDenied)
    {
        self::$auditDenied = (bool) $auditDenied;
    }

    /**
     * Liga/desliga o registro das negações no log (padrão true).
     *
     * @param bool $logDenied true registra no log.
     * @return void
     */
    public static function setLogDenied($logDenied)
    {
        self::$logDenied = (bool) $logDenied;
    }

    /**
     * Registra a regra de acesso de um tipo de entidade, usada por canAccessEntity() quando a ACL não libera.
     *
     * @param string $entityType Tipo da entidade. Ex.: 'pedido'.
     * @param callable(string $entityId, JUser $user, array<string, mixed> $contexto): bool $callback Devolve true se o usuário pode acessar.
     * @return void
     * @throws InvalidArgumentException Se o tipo for inválido ou $callback não for callable.
     */
    public static function registerEntityResolver($entityType, $callback)
    {
        $type = self::normalizeEntityType($entityType);

        if (!is_callable($callback)) {
            throw new InvalidArgumentException('O resolvedor de entidade deve ser um callable válido.');
        }

        self::$entityResolvers[$type] = $callback;
    }

    /**
     * Usuário informado, ou o usuário logado (JFactory::getUser()).
     *
     * @param JUser|null $user Usuário; qualquer outro valor usa o logado.
     * @return JUser
     */
    public static function user($user = null)
    {
        if ($user instanceof JUser) {
            return $user;
        }

        return JFactory::getUser();
    }

    /**
     * ID do usuário (0 para visitante).
     *
     * @param JUser|null $user Usuário; null usa o usuário logado.
     * @return int
     */
    public static function userId($user = null)
    {
        return (int) self::user($user)->id;
    }

    /**
     * Diz se o usuário está logado (id maior que 0).
     *
     * @param JUser|null $user Usuário; null usa o usuário logado.
     * @return bool
     */
    public static function isLoggedIn($user = null)
    {
        return self::userId($user) > 0;
    }

    /**
     * Diz se o usuário é visitante (não logado).
     *
     * @param JUser|null $user Usuário; null usa o usuário logado.
     * @return bool
     */
    public static function isGuest($user = null)
    {
        return !self::isLoggedIn($user);
    }

    /**
     * IDs dos grupos autorizados do usuário; lista vazia para visitante.
     *
     * @param JUser|null $user Usuário; null usa o usuário logado.
     * @return int[]
     */
    public static function groups($user = null)
    {
        try {
            $user = self::user($user);

            if (!self::isLoggedIn($user)) {
                return array();
            }

            $groups = $user->getAuthorisedGroups();

            if (!is_array($groups)) {
                return array();
            }

            return array_values(array_unique(array_map('intval', $groups)));
        } catch (Throwable $error) {
            self::log(
                'Falha ao recuperar grupos autorizados do usuário.',
                array('erro' => $error->getMessage()),
                'error'
            );

            return array();
        }
    }

    /**
     * IDs dos níveis de visualização (acesso) do usuário; lista vazia para visitante.
     *
     * @param JUser|null $user Usuário; null usa o usuário logado.
     * @return int[]
     */
    public static function viewLevels($user = null)
    {
        try {
            $user = self::user($user);

            if (!self::isLoggedIn($user)) {
                return array();
            }

            $levels = $user->getAuthorisedViewLevels();

            if (!is_array($levels)) {
                return array();
            }

            return array_values(array_unique(array_map('intval', $levels)));
        } catch (Throwable $error) {
            self::log(
                'Falha ao recuperar níveis de visualização do usuário.',
                array('erro' => $error->getMessage()),
                'error'
            );

            return array();
        }
    }

    /**
     * Diz se o usuário pertence ao grupo.
     *
     * @param int $groupId ID do grupo (maior que 0).
     * @param JUser|null $user Usuário; null usa o usuário logado.
     * @return bool
     */
    public static function hasGroup($groupId, $user = null)
    {
        $groupId = (int) $groupId;

        return $groupId > 0 && in_array($groupId, self::groups($user), true);
    }

    /**
     * Diz se o usuário pertence a pelo menos um dos grupos.
     *
     * @param int[] $groupIds IDs dos grupos.
     * @param JUser|null $user Usuário; null usa o usuário logado.
     * @return bool
     */
    public static function hasAnyGroup(array $groupIds, $user = null)
    {
        $userGroups = self::groups($user);

        foreach ($groupIds as $groupId) {
            if (in_array((int) $groupId, $userGroups, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Diz se o usuário pertence a todos os grupos.
     *
     * @param int[] $groupIds IDs dos grupos.
     * @param JUser|null $user Usuário; null usa o usuário logado.
     * @return bool
     */
    public static function hasAllGroups(array $groupIds, $user = null)
    {
        $userGroups = self::groups($user);

        foreach ($groupIds as $groupId) {
            if (!in_array((int) $groupId, $userGroups, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Diz se o usuário enxerga o nível de acesso (coluna 'access' do Joomla).
     *
     * @param int $accessLevel ID do nível de visualização.
     * @param JUser|null $user Usuário; null usa o usuário logado.
     * @return bool
     */
    public static function canView($accessLevel, $user = null)
    {
        $accessLevel = (int) $accessLevel;

        return $accessLevel > 0 && in_array($accessLevel, self::viewLevels($user), true);
    }

    /**
     * Monta o nome do asset da ACL: 'com_x', 'com_x.tipo' ou 'com_x.tipo.id'.
     *
     * @param string|null $component Componente; null usa o padrão.
     * @param string|null $entityType Tipo da entidade; vazio devolve só o componente.
     * @param int|string|null $entityId ID da entidade; vazio devolve 'com_x.tipo'.
     * @return string
     * @throws InvalidArgumentException Se componente, tipo ou id forem inválidos.
     *
     * @example PermissionHelper::asset('com_loja', 'pedido', 7); // 'com_loja.pedido.7'
     */
    public static function asset($component = null, $entityType = null, $entityId = null)
    {
        $component = self::normalizeComponent($component);

        if ($entityType === null || trim((string) $entityType) === '') {
            return $component;
        }

        $entityType = self::normalizeEntityType($entityType);

        if ($entityId === null || $entityId === '') {
            return $component . '.' . $entityType;
        }

        return $component . '.' . $entityType . '.' . self::normalizeEntityId($entityId);
    }

    /**
     * Diz se o usuário tem a ação no asset (ACL do Joomla). Visitante e erros devolvem false.
     *
     * @param string $action Ação. Ex.: 'core.edit', 'core.delete'.
     * @param string|null $asset Asset (ver asset()); null usa o componente padrão.
     * @param JUser|null $user Usuário; null usa o usuário logado.
     * @return bool
     *
     * @example PermissionHelper::can('core.edit', 'com_loja.pedido.7');
     */
    public static function can($action, $asset = null, $user = null)
    {
        try {
            $user = self::user($user);
            $action = self::normalizeAction($action);

            if (!self::isLoggedIn($user)) {
                return false;
            }

            if ($asset === null || trim((string) $asset) === '') {
                $asset = self::getDefaultComponent();
            }

            return (bool) $user->authorise($action, (string) $asset);
        } catch (Throwable $error) {
            self::log(
                'Falha ao validar permissão Joomla.',
                array(
                    'erro' => $error->getMessage(),
                    'action' => $action,
                    'asset' => $asset
                ),
                'error'
            );

            return false;
        }
    }

    /**
     * Diz se o usuário tem a ação no componente.
     *
     * @param string $action Ação. Ex.: 'core.manage'.
     * @param string|null $component Componente; null usa o padrão.
     * @param JUser|null $user Usuário; null usa o usuário logado.
     * @return bool
     * @throws InvalidArgumentException Se o componente for inválido.
     */
    public static function canComponent($action, $component = null, $user = null)
    {
        return self::can($action, self::normalizeComponent($component), $user);
    }

    /**
     * Diz se o usuário tem a ação sobre uma entidade (asset 'com_x.tipo.id').
     *
     * @param string $action Ação. Ex.: 'core.edit'.
     * @param string $entityType Tipo da entidade.
     * @param int|string $entityId ID da entidade.
     * @param string|null $component Componente; null usa o padrão.
     * @param JUser|null $user Usuário; null usa o usuário logado.
     * @return bool
     * @throws InvalidArgumentException Se tipo, id ou componente forem inválidos.
     */
    public static function canEntity($action, $entityType, $entityId, $component = null, $user = null)
    {
        $asset = self::asset($component, $entityType, $entityId);

        return self::can($action, $asset, $user);
    }

    /**
     * Diz se o usuário tem pelo menos uma das ações.
     *
     * @param string[] $actions Ações.
     * @param string|null $asset Asset; null usa o componente padrão.
     * @param JUser|null $user Usuário; null usa o usuário logado.
     * @return bool
     */
    public static function canAny(array $actions, $asset = null, $user = null)
    {
        foreach ($actions as $action) {
            if (self::can($action, $asset, $user)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Diz se o usuário tem todas as ações.
     *
     * @param string[] $actions Ações.
     * @param string|null $asset Asset; null usa o componente padrão.
     * @param JUser|null $user Usuário; null usa o usuário logado.
     * @return bool
     */
    public static function canAll(array $actions, $asset = null, $user = null)
    {
        foreach ($actions as $action) {
            if (!self::can($action, $asset, $user)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Diz se o usuário é administrador (core.admin no componente ou no root).
     *
     * @param string|null $component Componente; null usa o padrão.
     * @param JUser|null $user Usuário; null usa o usuário logado.
     * @return bool
     * @throws InvalidArgumentException Se o componente for inválido.
     */
    public static function isAdmin($component = null, $user = null)
    {
        $component = self::normalizeComponent($component);

        return self::can('core.admin', $component, $user) || self::can('core.admin', 'root.1', $user);
    }

    /**
     * Diz se o usuário gerencia o componente (core.manage) ou é administrador.
     *
     * @param string|null $component Componente; null usa o padrão.
     * @param JUser|null $user Usuário; null usa o usuário logado.
     * @return bool
     * @throws InvalidArgumentException Se o componente for inválido.
     */
    public static function isManager($component = null, $user = null)
    {
        $component = self::normalizeComponent($component);

        return self::can('core.manage', $component, $user) || self::isAdmin($component, $user);
    }

    /**
     * Diz se o usuário está na lista de IDs permitidos (atalho de isUserIn()).
     *
     * @param int[] $userIds IDs permitidos.
     * @param JUser|null $user Usuário; null usa o usuário logado.
     * @return bool
     */
    public static function isAllowedUser(array $userIds, $user = null)
    {
        return self::isUserIn($userIds, $user);
    }

    /**
     * Diz se o ID está na lista de IDs permitidos.
     *
     * @param int $userId ID a conferir (maior que 0).
     * @param int[] $userIds IDs permitidos.
     * @return bool
     */
    public static function allowsUser($userId, array $userIds)
    {
        $userId = (int) $userId;

        return $userId > 0 && in_array($userId, array_map('intval', $userIds), true);
    }

    /**
     * Diz se o usuário está entre os IDs permitidos. Visitante sempre false.
     *
     * @param int|int[] $allowedUserIds ID ou lista de IDs; também aceita IDs como argumentos soltos, com o JUser por último.
     * @param JUser|null $user Usuário; null usa o logado.
     * @return bool
     *
     * @example PermissionHelper::isUserIn([1, 5, 9]);
     */
    public static function isUserIn($allowedUserIds, $user = null)
    {
        if (func_num_args() > 2 || (!is_array($allowedUserIds) && !($user instanceof JUser) && $user !== null && is_numeric($user))) {
            $args = func_get_args();
            $lastArg = end($args);

            if ($lastArg instanceof JUser) {
                $user = array_pop($args);
            } else {
                $user = null;
            }

            $allowedUserIds = $args;
        }

        $userId = self::userId($user);

        if ($userId <= 0) {
            return false;
        }

        if (!is_array($allowedUserIds)) {
            $allowedUserIds = array($allowedUserIds);
        }

        $sanitizedIds = array();

        foreach ($allowedUserIds as $id) {
            $id = (int) $id;

            if ($id > 0) {
                $sanitizedIds[] = $id;
            }
        }

        return in_array($userId, $sanitizedIds, true);
    }

    /**
     * Executa uma regra personalizada: devolve o bool do callback, ou false se não for callable ou lançar erro.
     *
     * @param callable(JUser $user, array<string, mixed> $context): mixed $callback Regra.
     * @param JUser|null $user Usuário; null usa o usuário logado.
     * @param array<string, mixed> $context Dados repassados ao callback.
     * @return bool
     */
    public static function evaluate($callback, $user = null, array $context = array())
    {
        try {
            if (!is_callable($callback)) {
                return false;
            }

            return (bool) call_user_func($callback, self::user($user), $context);
        } catch (Throwable $error) {
            self::log(
                'Falha ao executar regra de permissão customizada.',
                array('erro' => $error->getMessage()),
                'error'
            );

            return false;
        }
    }

    /**
     * Diz se o usuário acessa a entidade: administrador, ACL do asset ou resolvedor registrado por registerEntityResolver().
     *
     * Visitante e dados inválidos devolvem false (não lança).
     *
     * @param string $entityType Tipo da entidade.
     * @param int|string $entityId ID da entidade.
     * @param string $action Ação da ACL (padrão 'core.view').
     * @param string|null $component Componente; null usa o padrão.
     * @param JUser|null $user Usuário; null usa o usuário logado.
     * @param array<string, mixed> $context Dados repassados ao resolvedor.
     * @return bool
     */
    public static function canAccessEntity($entityType, $entityId, $action = 'core.view', $component = null, $user = null, array $context = array())
    {
        try {
            $user = self::user($user);
            $entityType = self::normalizeEntityType($entityType);
            $entityId = self::normalizeEntityId($entityId);
            $component = self::normalizeComponent($component);

            if (!self::isLoggedIn($user)) {
                return false;
            }

            if (self::isAdmin($component, $user)) {
                return true;
            }

            if (self::canEntity($action, $entityType, $entityId, $component, $user)) {
                return true;
            }

            if (isset(self::$entityResolvers[$entityType])) {
                $resolverContext = array_merge($context, array(
                    'entity_type' => $entityType,
                    'entity_id' => $entityId,
                    'component' => $component,
                    'action' => $action
                ));

                return (bool) call_user_func(self::$entityResolvers[$entityType], $entityId, $user, $resolverContext);
            }

            return false;
        } catch (Throwable $error) {
            self::log(
                'Falha ao validar acesso à entidade.',
                array(
                    'erro' => $error->getMessage(),
                    'entity_type' => $entityType,
                    'entity_id' => $entityId
                ),
                'error'
            );

            return false;
        }
    }

    /**
     * Confere o token CSRF do Joomla em qualquer formato: campo do formulário, cabeçalho X-CSRF-Token (Vigia.js, fetch, axios) ou corpo JSON {"<token>": 1}.
     *
     * @param string $method Onde procurar o campo: 'post' (padrão), 'get' ou 'request'.
     * @return bool
     */
    public static function hasValidToken($method = 'post')
    {
        try {
            $token = (string) JSession::getFormToken();

            if ($token === '') {
                return false;
            }

            $header = isset($_SERVER['HTTP_X_CSRF_TOKEN']) ? trim((string) $_SERVER['HTTP_X_CSRF_TOKEN']) : '';

            if ($header !== '' && hash_equals($token, $header)) {
                return true;
            }

            $input = self::app()->input;
            $source = strtolower((string) $method) === 'get' ? $input->get : ($method === 'request' ? $input : $input->post);

            if ((string) $source->get($token, '', 'alnum') === '1') {
                return true;
            }

            $contentType = isset($_SERVER['CONTENT_TYPE']) ? strtolower((string) $_SERVER['CONTENT_TYPE']) : '';

            if (strpos($contentType, 'json') !== false) {
                $body = json_decode((string) file_get_contents('php://input'), true);

                if (is_array($body) && isset($body[$token]) && (string) $body[$token] === '1') {
                    return true;
                }
            }
        } catch (Throwable $error) {
            self::log('Falha ao conferir o token CSRF.', array('erro' => $error->getMessage()), 'error');
        }

        return false;
    }

    /**
     * Exige o token CSRF: se faltar ou estiver errado, registra, responde 403 e devolve false.
     *
     * @param string $message Mensagem mostrada ao negar.
     * @param string $method Onde procurar o campo: 'post' (padrão), 'get' ou 'request'.
     * @param string|null $redirect URL para redirecionar quando negar (em requisição JSON responde 401/403 e encerra).
     * @return bool true se o token for válido.
     *
     * @example if (!PermissionHelper::requireToken()) { return; }
     */
    public static function requireToken($message = 'Sua sessão expirou. Recarregue a página e tente novamente.', $method = 'post', $redirect = null)
    {
        if (self::hasValidToken($method)) {
            return true;
        }

        self::registerDenied('csrf.token', null, $message, array());
        self::respondDenied(403, $message, $redirect, array());

        return false;
    }

    /**
     * Exige usuário logado. Se negar: registra no log/auditoria e responde (JSON 401/403 e encerra, ou mensagem + redirect); devolve false.
     *
     * @param string $message Mensagem mostrada ao negar.
     * @param string|null $redirect URL para redirecionar quando negar (em requisição JSON responde 401/403 e encerra).
     * @param array<string, mixed> $context Dados extras para o log/auditoria de negação.
     * @return JUser|false O usuário logado, ou false se negou.
     */
    public static function requireLogin($message = 'Usuário não autenticado.', $redirect = null, array $context = array())
    {
        $user = self::user();

        if (self::isLoggedIn($user)) {
            return $user;
        }

        self::registerDenied('login', null, $message, $context);
        self::respondDenied(401, $message, $redirect, $context);

        return false;
    }

    /**
     * Exige a ação no asset. Visitante recebe 401; sem permissão recebe 403. Se negar: registra no log/auditoria e responde (JSON 401/403 e encerra, ou mensagem + redirect); devolve false.
     *
     * @param string $action Ação. Ex.: 'core.edit'.
     * @param string|null $asset Asset; null usa o componente padrão.
     * @param string $message Mensagem mostrada ao negar.
     * @param string|null $redirect URL para redirecionar quando negar (em requisição JSON responde 401/403 e encerra).
     * @param array<string, mixed> $context Dados extras para o log/auditoria de negação.
     * @return bool|JUser true se permitido; false se negou (ou o resultado de requireLogin() para visitante).
     *
     * @example if (!PermissionHelper::require('core.edit', 'com_loja')) { return; }
     */
    public static function require($action, $asset = null, $message = 'Você não possui permissão para esta operação.', $redirect = null, array $context = array())
    {
        $user = self::user();

        if (!self::isLoggedIn($user)) {
            return self::requireLogin('Usuário não autenticado.', $redirect, $context);
        }

        if (self::can($action, $asset, $user)) {
            return true;
        }

        self::registerDenied($action, $asset, $message, $context);
        self::respondDenied(403, $message, $redirect, $context);

        return false;
    }

    /**
     * Exige a ação no componente (como require()).
     *
     * @param string $action Ação. Ex.: 'core.manage'.
     * @param string|null $component Componente; null usa o padrão.
     * @param string $message Mensagem mostrada ao negar.
     * @param string|null $redirect URL para redirecionar quando negar (em requisição JSON responde 401/403 e encerra).
     * @param array<string, mixed> $context Dados extras para o log/auditoria de negação.
     * @return bool|JUser Ver require().
     * @throws InvalidArgumentException Se o componente for inválido.
     */
    public static function requireComponent($action, $component = null, $message = 'Você não possui permissão para esta operação.', $redirect = null, array $context = array())
    {
        return self::require($action, self::normalizeComponent($component), $message, $redirect, $context);
    }

    /**
     * Exige a ação sobre uma entidade pela ACL (como require()).
     *
     * @param string $action Ação. Ex.: 'core.edit'.
     * @param string $entityType Tipo da entidade.
     * @param int|string $entityId ID da entidade.
     * @param string|null $component Componente; null usa o padrão.
     * @param string $message Mensagem mostrada ao negar.
     * @param string|null $redirect URL para redirecionar quando negar (em requisição JSON responde 401/403 e encerra).
     * @param array<string, mixed> $context Dados extras para o log/auditoria de negação.
     * @return bool|JUser Ver require().
     * @throws InvalidArgumentException Se tipo, id ou componente forem inválidos.
     */
    public static function requireEntity($action, $entityType, $entityId, $component = null, $message = 'Você não possui permissão para acessar este registro.', $redirect = null, array $context = array())
    {
        $asset = self::asset($component, $entityType, $entityId);

        $context = array_merge(
            $context,
            array(
                'entity_type' => $entityType,
                'entity_id' => $entityId
            )
        );

        return self::require($action, $asset, $message, $redirect, $context);
    }

    /**
     * Exige acesso à entidade (ACL ou resolvedor, como canAccessEntity()).
     *
     * @param string $entityType Tipo da entidade.
     * @param int|string $entityId ID da entidade.
     * @param string $action Ação da ACL (padrão 'core.view').
     * @param string|null $component Componente; null usa o padrão.
     * @param string $message Mensagem mostrada ao negar.
     * @param string|null $redirect URL para redirecionar quando negar (em requisição JSON responde 401/403 e encerra).
     * @param array<string, mixed> $context Dados extras para o log/auditoria de negação.
     * @return bool|JUser Ver require().
     */
    public static function requireAccessEntity($entityType, $entityId, $action = 'core.view', $component = null, $message = 'Você não possui permissão para acessar este registro.', $redirect = null, array $context = array())
    {
        $user = self::user();

        if (!self::isLoggedIn($user)) {
            return self::requireLogin('Usuário não autenticado.', $redirect, $context);
        }

        if (self::canAccessEntity($entityType, $entityId, $action, $component, $user, $context)) {
            return true;
        }

        $context = array_merge(
            $context,
            array(
                'entity_type' => $entityType,
                'entity_id' => $entityId
            )
        );

        self::registerDenied($action, self::asset($component, $entityType, $entityId), $message, $context);
        self::respondDenied(403, $message, $redirect, $context);

        return false;
    }

    /**
     * Exige pelo menos uma das ações (como require()).
     *
     * @param string[] $actions Ações.
     * @param string|null $asset Asset; null usa o componente padrão.
     * @param string $message Mensagem mostrada ao negar.
     * @param string|null $redirect URL para redirecionar quando negar (em requisição JSON responde 401/403 e encerra).
     * @param array<string, mixed> $context Dados extras para o log/auditoria de negação.
     * @return bool|JUser Ver require().
     */
    public static function requireAny(array $actions, $asset = null, $message = 'Você não possui permissão para esta operação.', $redirect = null, array $context = array())
    {
        $user = self::user();

        if (!self::isLoggedIn($user)) {
            return self::requireLogin('Usuário não autenticado.', $redirect, $context);
        }

        if (self::canAny($actions, $asset, $user)) {
            return true;
        }

        self::registerDenied(implode('|', $actions), $asset, $message, $context);
        self::respondDenied(403, $message, $redirect, $context);

        return false;
    }

    /**
     * Exige todas as ações (como require()).
     *
     * @param string[] $actions Ações.
     * @param string|null $asset Asset; null usa o componente padrão.
     * @param string $message Mensagem mostrada ao negar.
     * @param string|null $redirect URL para redirecionar quando negar (em requisição JSON responde 401/403 e encerra).
     * @param array<string, mixed> $context Dados extras para o log/auditoria de negação.
     * @return bool|JUser Ver require().
     */
    public static function requireAll(array $actions, $asset = null, $message = 'Você não possui todas as permissões necessárias para esta operação.', $redirect = null, array $context = array())
    {
        $user = self::user();

        if (!self::isLoggedIn($user)) {
            return self::requireLogin('Usuário não autenticado.', $redirect, $context);
        }

        if (self::canAll($actions, $asset, $user)) {
            return true;
        }

        self::registerDenied(implode('&', $actions), $asset, $message, $context);
        self::respondDenied(403, $message, $redirect, $context);

        return false;
    }

    /**
     * Exige que o usuário pertença ao grupo (como require()).
     *
     * @param int $groupId ID do grupo.
     * @param string $message Mensagem mostrada ao negar.
     * @param string|null $redirect URL para redirecionar quando negar (em requisição JSON responde 401/403 e encerra).
     * @param array<string, mixed> $context Dados extras para o log/auditoria de negação.
     * @return bool|JUser Ver require().
     */
    public static function requireGroup($groupId, $message = 'Você não possui permissão para esta operação.', $redirect = null, array $context = array())
    {
        $user = self::user();

        if (!self::isLoggedIn($user)) {
            return self::requireLogin('Usuário não autenticado.', $redirect, $context);
        }

        if (self::hasGroup($groupId, $user)) {
            return true;
        }

        self::registerDenied('group.' . (int) $groupId, null, $message, $context);
        self::respondDenied(403, $message, $redirect, $context);

        return false;
    }

    /**
     * Exige que o usuário pertença a pelo menos um dos grupos (como require()).
     *
     * @param int[] $groupIds IDs dos grupos.
     * @param string $message Mensagem mostrada ao negar.
     * @param string|null $redirect URL para redirecionar quando negar (em requisição JSON responde 401/403 e encerra).
     * @param array<string, mixed> $context Dados extras para o log/auditoria de negação.
     * @return bool|JUser Ver require().
     */
    public static function requireAnyGroup(array $groupIds, $message = 'Você não possui permissão para esta operação.', $redirect = null, array $context = array())
    {
        $user = self::user();

        if (!self::isLoggedIn($user)) {
            return self::requireLogin('Usuário não autenticado.', $redirect, $context);
        }

        if (self::hasAnyGroup($groupIds, $user)) {
            return true;
        }

        self::registerDenied('groups.' . implode(',', $groupIds), null, $message, $context);
        self::respondDenied(403, $message, $redirect, $context);

        return false;
    }

    /**
     * Exige que o usuário esteja na lista de IDs (atalho de requireUserIn()).
     *
     * @param int[] $userIds IDs permitidos.
     * @param string $message Mensagem mostrada ao negar.
     * @param string|null $redirect URL para redirecionar quando negar (em requisição JSON responde 401/403 e encerra).
     * @param array<string, mixed> $context Dados extras para o log/auditoria de negação.
     * @return bool|JUser Ver require().
     */
    public static function requireAllowedUser(array $userIds, $message = 'Você não possui permissão para esta operação.', $redirect = null, array $context = array())
    {
        return self::requireUserIn($userIds, $message, $redirect, $context);
    }

    /**
     * Exige que o usuário esteja entre os IDs permitidos (como require()).
     *
     * @param int|int[] $allowedUserIds ID ou lista de IDs permitidos.
     * @param string $message Mensagem mostrada ao negar.
     * @param string|null $redirect URL para redirecionar quando negar (em requisição JSON responde 401/403 e encerra).
     * @param array<string, mixed> $context Dados extras para o log/auditoria de negação.
     * @return bool|JUser Ver require().
     */
    public static function requireUserIn($allowedUserIds, $message = 'Você não possui permissão para acessar esta área.', $redirect = null, array $context = array())
    {
        $user = self::user();

        if (!self::isLoggedIn($user)) {
            return self::requireLogin('Usuário não autenticado.', $redirect, $context);
        }

        if (self::isUserIn($allowedUserIds, $user)) {
            return true;
        }

        $context = array_merge($context, array(
            'allowed_ids' => is_array($allowedUserIds) ? $allowedUserIds : array($allowedUserIds)
        ));

        self::registerDenied('allowed_user_ids', null, $message, $context);
        self::respondDenied(403, $message, $redirect, $context);

        return false;
    }

    /**
     * Exige que a regra personalizada devolva true (como require()).
     *
     * @param callable(JUser $user, array<string, mixed> $context): mixed $callback Regra (ver evaluate()).
     * @param string $message Mensagem mostrada ao negar.
     * @param string|null $redirect URL para redirecionar quando negar (em requisição JSON responde 401/403 e encerra).
     * @param array<string, mixed> $context Dados extras para o log/auditoria de negação.
     * @return bool|JUser Ver require().
     */
    public static function requireCallback($callback, $message = 'Você não possui permissão para esta operação.', $redirect = null, array $context = array())
    {
        $user = self::user();

        if (!self::isLoggedIn($user)) {
            return self::requireLogin('Usuário não autenticado.', $redirect, $context);
        }

        if (self::evaluate($callback, $user, $context)) {
            return true;
        }

        self::registerDenied('callback', null, $message, $context);
        self::respondDenied(403, $message, $redirect, $context);

        return false;
    }
}