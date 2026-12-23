<?php

// Bloqueia só o acesso direto pela URL; carrega no Joomla, Laravel ou PHP puro.
if (!defined('_JEXEC') && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    die('Acesso restrito.');
}

if (!class_exists('OrmTables')) {
    require_once __DIR__ . '/OrmTables.php';
}

/**
 * Usuário, grupos e perfil num lugar só, sobre as tabelas do Joomla:
 * #__users, #__usergroups e #__user_usergroup_map.
 *
 * ---- Grupos -------------------------------------------------------------
 *
 *   UserHelper::inGroup(15);                       // pelo id
 *   UserHelper::inGroup('Gerentes');               // pelo nome (title)
 *   UserHelper::inGroup('gerentes');               // pelo apelido (setGroupAliases)
 *   UserHelper::inAnyGroup(['Gerentes', 'TI']);
 *   UserHelper::inAllGroups([15, 25]);
 *   UserHelper::inGroupDirect('Gerentes');         // sem herança
 *
 *   UserHelper::groups();        // [15 => 'Gerentes', 25 => 'TI', ...]
 *   UserHelper::groupNames();    // ['Gerentes', 'TI', ...]
 *   UserHelper::groupTitle(15);  // 'Gerentes'
 *   UserHelper::groupPath(15);   // 'Public > Registered > Gerentes'
 *
 *   UserHelper::whenInGroup('TI', function () { ... }, function () { ... });
 *   UserHelper::requireGroup('Gerentes');          // nega com 403 padrão
 *
 *   UserHelper::usersInGroup('Gerentes');          // membros (sem dados sensíveis)
 *   UserHelper::emailsInGroup('Gerentes');         // para o EmailSendHelper
 *
 * Herança: como no ACL do Joomla, quem está num grupo filho também é
 * considerado membro dos grupos pai. inGroup() segue essa regra;
 * inGroupDirect() olha só os grupos em que o usuário foi colocado.
 *
 * Nome inexistente nunca libera acesso: o grupo não é resolvido, a
 * checagem dá false e um aviso vai para o log.
 *
 * ---- Apelidos (evitam id fixo espalhado pelo código) ------------------
 *
 *   UserHelper::setGroupAliases([
 *       'gerentes' => 15,
 *       'ti'       => [25, 26],
 *       'diretoria'=> 'Diretoria Executiva',
 *   ]);
 *
 * ---- Perfil -------------------------------------------------------------
 *
 *   UserHelper::toApi();          // perfil seguro para devolver em JSON
 *   UserHelper::firstName();      // 'Maria'
 *   UserHelper::cpfMasked();      // '***.456.789-**'
 *   UserHelper::cooperativa();    // ['central' => '300', 'singular' => '300', 'pa' => '0', 'uf' => 'DF']
 *
 * Nada aqui devolve password, activation, otpKey, otep ou password_clear.
 *
 * @see docs/user-helper.html
 */
class UserHelper
{
    /** @var string Tabela de usuários do Joomla. */
    const TABLE_USERS = '#__users';

    /** @var string Tabela de grupos do Joomla. */
    const TABLE_GROUPS = '#__usergroups';

    /** @var string Tabela que liga usuário a grupo. */
    const TABLE_MAP = '#__user_usergroup_map';

    /** @var string[] Campos de #__users que podem sair do helper (lista de permitidos: coluna nova não vaza sozinha). */
    const USER_FIELDS = ['id', 'name', 'username', 'email', 'block', 'sendEmail', 'registerDate', 'lastvisitDate', 'requireReset'];

    /** @var string[] Campos que nunca saem do helper (senha, ativação, 2FA...). */
    const SENSITIVE_FIELDS = ['password', 'password_clear', 'activation', 'otpKey', 'otep', 'lastResetTime', 'resetCount', 'params'];

    /** @var string Data nula do Joomla ('0000-00-00 00:00:00'). */
    const NULL_DATE = '0000-00-00 00:00:00';

    /** @var string Tipo de usuário pela posição na cooperativa (userType()): CCS. */
    const TYPE_CCS = 'CCS';

    /** @var string Tipo de usuário: cooperativa central. */
    const TYPE_CENTRAL = 'CENTRAL';

    /** @var string Tipo de usuário: sede da cooperativa singular (PA = 0). */
    const TYPE_SINGULAR = 'SINGULAR';

    /** @var string Tipo de usuário: posto de atendimento. */
    const TYPE_PA = 'PA';

    /** @var string Tipo de usuário: qualquer outro caso. */
    const TYPE_OUTRO = 'OUTRO';

    // Códigos de "singular" que identificam o CCS.
    private static $ccsCodes = [6004, 300, 1, 9805, 310, 382, 9986, 309];

    private static $groupAliases = [];

    // null = conexão do Joomla; ou nome registrado no DbConnectionHelper.
    private static $connection = null;

    private static $dadosPessoaisResolver = null;

    private static $cacheSeconds = 0;

    private static $logCategory = 'user_helper';

    // Cache da requisição.
    private static $catalog = null;

    private static $memo = [];

    /* =================================================================
     * Configuração
     * ================================================================= */

    /**
     * Define apelidos de grupo (apelido => id, nome ou lista de ids/nomes), para não espalhar id fixo pelo código.
     *
     * @param array<string, int|string|array<int, int|string>> $aliases Mapa apelido => grupo(s). Ex.: ['gerentes' => 15, 'ti' => [25, 26]].
     * @param bool $merge true (padrão) soma aos apelidos já definidos; false substitui.
     * @return void
     */
    public static function setGroupAliases(array $aliases, $merge = true)
    {
        $normalized = [];

        foreach ($aliases as $alias => $groups) {
            $normalized[self::normalizeText($alias)] = $groups;
        }

        self::$groupAliases = $merge ? array_merge(self::$groupAliases, $normalized) : $normalized;
    }

    /**
     * Apelidos de grupo definidos (chaves normalizadas: minúsculas e sem acento).
     *
     * @return array<string, int|string|array<int, int|string>>
     */
    public static function groupAliases()
    {
        return self::$groupAliases;
    }

    /**
     * Define a função que devolve os dados pessoais de um usuário a partir do id.
     *
     * Sem ela, só o usuário logado tem dados pessoais (via JFactory::getDadosPessoais()).
     *
     * @param callable(int $userId): (array<string, mixed>|object|null)|null $resolver Devolve array ou objeto; null remove.
     * @return void
     *
     * @example UserHelper::setDadosPessoaisResolver(fn($id) => OrmTables::table('#__dados_pessoais')->findBy('user_id', $id));
     */
    public static function setDadosPessoaisResolver($resolver = null)
    {
        self::assertOptionalCallable($resolver, __METHOD__, 1, 'resolver');
        self::$dadosPessoaisResolver = $resolver;
        self::$memo = [];
    }

    /**
     * Guarda o catálogo de grupos no CacheHelper por N segundos (0 = só na requisição). Depois de criar/renomear grupo, chame clearCache().
     *
     * @param int $seconds Duração do cache em segundos.
     * @return void
     */
    public static function setCacheSeconds($seconds)
    {
        self::$cacheSeconds = max(0, (int) $seconds);
    }

    /**
     * Define a conexão onde estão #__users/#__usergroups (null = a do Joomla) e limpa o cache.
     *
     * @param string|null $connection Nome registrado no DbConnectionHelper, ou null.
     * @return void
     *
     * @example UserHelper::setConnection('portal');
     */
    public static function setConnection($connection)
    {
        self::$connection = $connection;
        self::clearCache();
    }

    /**
     * Define a categoria dos logs do helper (padrão 'user_helper').
     *
     * @param string $category Categoria.
     * @return void
     */
    public static function setLogCategory($category)
    {
        self::$logCategory = (string) $category;
    }

    /**
     * Limpa o cache de grupos e as consultas guardadas na requisição.
     *
     * @return void
     */
    public static function clearCache()
    {
        self::$catalog = null;
        self::$memo = [];

        if (self::hasHelper('CacheHelper')) {
            try {
                CacheHelper::forget('user_helper:groups');
            } catch (Throwable $error) {
            }
        }
    }

    /* =================================================================
     * Usuário atual e busca de usuários
     * ================================================================= */

    /**
     * Objeto do usuário logado (JUser), ou o informado se já for objeto. Fora do Joomla devolve a linha segura de #__users ou null.
     *
     * @param int|string|object|null $user null (logado), JUser/objeto, ou id/username/e-mail para buscar.
     * @return JUser|stdClass|null
     */
    public static function current($user = null)
    {
        if (is_object($user) && !($user instanceof stdClass)) {
            return $user;
        }

        if ($user !== null) {
            return self::find($user);
        }

        if (class_exists('JFactory')) {
            try {
                return JFactory::getUser();
            } catch (Throwable $error) {
            }
        }

        if (class_exists('PlatformHelper')) {
            $id = PlatformHelper::userId();

            return $id ? self::find($id) : null;
        }

        return null;
    }

    /**
     * ID do usuário (0 se não houver).
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return int
     */
    public static function id($user = null)
    {
        if (is_int($user) || (is_string($user) && ctype_digit($user))) {
            return (int) $user;
        }

        if (is_array($user)) {
            return isset($user['id']) ? (int) $user['id'] : 0;
        }

        if (is_object($user)) {
            return isset($user->id) ? (int) $user->id : 0;
        }

        if (is_string($user) && trim($user) !== '') {
            $row = self::find($user);

            return $row ? (int) $row->id : 0;
        }

        $current = self::current();

        return $current && isset($current->id) ? (int) $current->id : 0;
    }

    /**
     * Diz se há usuário logado (id maior que 0).
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return bool
     */
    public static function isLoggedIn($user = null)
    {
        return self::id($user) > 0;
    }

    /**
     * Diz se o usuário é visitante (não logado).
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return bool
     */
    public static function isGuest($user = null)
    {
        return !self::isLoggedIn($user);
    }

    /**
     * Diz se o usuário informado é o usuário logado.
     *
     * @param int|string|object|array<string, mixed> $user Usuário (ver id()).
     * @return bool
     */
    public static function isCurrent($user)
    {
        $id = self::id($user);

        return $id > 0 && $id === self::id();
    }

    /**
     * Linha segura de #__users por id, username ou e-mail (sem senha e dados sensíveis). null se não existir.
     *
     * @param int|string|object|array<string, mixed>|null $login Id, username, e-mail ou objeto/array com 'id'.
     * @return stdClass Campos: id, name, username, email, block, sendEmail, registerDate, lastvisitDate, requireReset. Ou null.
     */
    public static function find($login)
    {
        if ($login === null || $login === '' || $login === 0) {
            return null;
        }

        if (is_object($login) || is_array($login)) {
            $login = self::id($login);
        }

        $key = 'find:' . strtolower((string) $login);

        if (array_key_exists($key, self::$memo)) {
            return self::$memo[$key];
        }

        $query = self::usersTable()->select(self::USER_FIELDS);

        if (is_int($login) || ctype_digit((string) $login)) {
            $query->where('id', (int) $login);
        } elseif (strpos((string) $login, '@') !== false) {
            $query->where('email', trim((string) $login));
        } else {
            $query->where('username', trim((string) $login));
        }

        $row = self::safeRow($query->first());

        self::$memo[$key] = $row;

        if ($row) {
            self::$memo['find:' . (int) $row->id] = $row;
        }

        return $row;
    }

    /**
     * Como find(), mas lança exceção se o usuário não existir.
     *
     * @param int|string|object|array<string, mixed>|null $login Id, username ou e-mail.
     * @return stdClass Campos: id, name, username, email, block, sendEmail, registerDate, lastvisitDate, requireReset.
     * @throws RuntimeException Código 404 se não encontrar.
     */
    public static function findOrFail($login)
    {
        $row = self::find($login);

        if ($row === null) {
            throw new RuntimeException('Usuário não encontrado.', 404);
        }

        return $row;
    }

    /**
     * Linhas seguras de vários usuários, em ordem de nome.
     *
     * @param int[] $ids IDs dos usuários.
     * @return array<int, stdClass> Ver find() para os campos.
     */
    public static function findMany(array $ids)
    {
        $ids = self::intList($ids);

        if (!$ids) {
            return [];
        }

        $rows = self::usersTable()->select(self::USER_FIELDS)->whereIn('id', $ids)->orderBy('name')->get();

        return array_map([__CLASS__, 'safeRow'], $rows);
    }

    /**
     * Diz se o usuário existe.
     *
     * @param int|string|object|array<string, mixed>|null $login Id, username ou e-mail.
     * @return bool
     */
    public static function exists($login)
    {
        return self::find($login) !== null;
    }

    /**
     * Diz se o e-mail já está em uso.
     *
     * @param string $email E-mail.
     * @param int|null $exceptUserId Ignora este usuário (para edição).
     * @return bool
     */
    public static function emailExists($email, $exceptUserId = null)
    {
        $query = self::usersTable()->where('email', trim((string) $email));

        if ($exceptUserId) {
            $query->where('id', '!=', (int) $exceptUserId);
        }

        return $query->exists();
    }

    /**
     * Diz se o username já está em uso.
     *
     * @param string $username Username.
     * @param int|null $exceptUserId Ignora este usuário (para edição).
     * @return bool
     */
    public static function usernameExists($username, $exceptUserId = null)
    {
        $query = self::usersTable()->where('username', trim((string) $username));

        if ($exceptUserId) {
            $query->where('id', '!=', (int) $exceptUserId);
        }

        return $query->exists();
    }

    /**
     * Busca por nome, username ou e-mail (autocomplete, select de usuários).
     *
     * @param string $term Texto procurado; vazio devolve [].
     * @param int $limit Máximo de resultados (mínimo 1).
     * @param bool $onlyActive true (padrão) ignora bloqueados.
     * @return array<int, stdClass> Ver find() para os campos.
     */
    public static function search($term, $limit = 20, $onlyActive = true)
    {
        $term = trim((string) $term);

        if ($term === '') {
            return [];
        }

        $query = self::usersTable()
            ->select(self::USER_FIELDS)
            ->whereGroup(function ($q) use ($term) {
                $q->whereLike('name', $term)
                    ->orWhereLike('username', $term)
                    ->orWhereLike('email', $term);
            })
            ->orderBy('name')
            ->limit(max(1, (int) $limit));

        if ($onlyActive) {
            $query->where('block', 0);
        }

        return array_map([__CLASS__, 'safeRow'], $query->get());
    }

    /**
     * Lista de usuários com filtros. Com 'page' devolve o array do OrmBase::paginate() (itens em 'itens'); sem, devolve a lista.
     *
     * @param array<string, mixed> $filters Filtros: 'group' (id, nome, apelido ou lista), 'descendants' (bool, inclui subgrupos), 'term' (string),
     *                                        'blocked' (true, false ou null = todos), 'ids' (int[]), 'order' (campo de USER_FIELDS), 'direction' ('ASC'|'DESC'),
     *                                        'page' (int), 'per_page' (int, padrão 20), 'limit' (int).
     * @return array<int|string, mixed> Lista de stdClass (ver find()) ou, com 'page', o resultado paginado.
     *
     * @example UserHelper::users(['group' => 'Gerentes', 'blocked' => false]);
     */
    public static function users(array $filters = [])
    {
        $query = self::usersTable()->select(self::USER_FIELDS);

        if (isset($filters['group']) && $filters['group'] !== '' && $filters['group'] !== null) {
            $groupIds = self::resolveGroupIds($filters['group']);

            if (!empty($filters['descendants'])) {
                $groupIds = self::expandDescendants($groupIds);
            }

            $userIds = self::userIdsForGroupIds($groupIds);
            $query->whereIn('id', $userIds);
        }

        if (!empty($filters['term'])) {
            $term = trim((string) $filters['term']);
            $query->whereGroup(function ($q) use ($term) {
                $q->whereLike('name', $term)->orWhereLike('username', $term)->orWhereLike('email', $term);
            });
        }

        if (array_key_exists('blocked', $filters) && $filters['blocked'] !== null) {
            $query->where('block', $filters['blocked'] ? 1 : 0);
        }

        if (!empty($filters['ids'])) {
            $query->whereIn('id', self::intList((array) $filters['ids']));
        }

        $order = isset($filters['order']) && in_array($filters['order'], self::USER_FIELDS, true) ? $filters['order'] : 'name';
        $direction = isset($filters['direction']) && strtoupper($filters['direction']) === 'DESC' ? 'DESC' : 'ASC';
        $query->orderBy($order, $direction);

        if (!empty($filters['page'])) {
            $result = $query->paginate(isset($filters['per_page']) ? (int) $filters['per_page'] : 20, (int) $filters['page']);
            $result['itens'] = array_map([__CLASS__, 'safeRow'], $result['itens']);

            return $result;
        }

        if (!empty($filters['limit'])) {
            $query->limit((int) $filters['limit']);
        }

        return array_map([__CLASS__, 'safeRow'], $query->get());
    }

    /**
     * [id => nome] para montar <select>. Por padrão só usuários ativos.
     *
     * @param array<string, mixed> $filters Mesmos filtros de users() ('page' é ignorado).
     * @return array<int, string>
     */
    public static function userOptions(array $filters = [])
    {
        $filters['blocked'] = array_key_exists('blocked', $filters) ? $filters['blocked'] : false;
        unset($filters['page']);

        $options = [];

        foreach (self::users($filters) as $user) {
            $options[(int) $user->id] = $user->name;
        }

        return $options;
    }

    /* =================================================================
     * Status da conta
     * ================================================================= */

    /**
     * Diz se a conta está bloqueada (usuário inexistente conta como bloqueado).
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return bool
     */
    public static function isBlocked($user = null)
    {
        $row = self::row($user);

        return $row ? (int) $row->block === 1 : true;
    }

    /**
     * Diz se a conta está ativa (inverso de isBlocked()).
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return bool
     */
    public static function isActive($user = null)
    {
        return !self::isBlocked($user);
    }

    /**
     * Diz se o usuário precisa trocar a senha no próximo acesso.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return bool
     */
    public static function mustResetPassword($user = null)
    {
        $row = self::row($user);

        return $row ? (int) $row->requireReset === 1 : false;
    }

    /**
     * Diz se o usuário recebe e-mails do sistema.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return bool
     */
    public static function receivesSystemEmails($user = null)
    {
        $row = self::row($user);

        return $row ? (int) $row->sendEmail === 1 : false;
    }

    /**
     * Data de cadastro ('AAAA-MM-DD HH:MM:SS' UTC), ou null.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return string|null
     */
    public static function registeredAt($user = null)
    {
        $row = self::row($user);

        return $row ? self::dateOrNull($row->registerDate) : null;
    }

    /**
     * Data do último acesso ('AAAA-MM-DD HH:MM:SS' UTC), ou null se nunca acessou.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return string|null
     */
    public static function lastVisitAt($user = null)
    {
        $row = self::row($user);

        return $row ? self::dateOrNull($row->lastvisitDate) : null;
    }

    /**
     * Último acesso em texto: 'há 3 dias', ou 'nunca acessou'.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return string
     */
    public static function lastVisitRelative($user = null)
    {
        $date = self::lastVisitAt($user);

        if ($date === null) {
            return 'nunca acessou';
        }

        return class_exists('DateHelper') ? DateHelper::relative($date) : $date;
    }

    /**
     * Dias desde o último acesso; null se nunca acessou.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return int|null
     */
    public static function daysSinceLastVisit($user = null)
    {
        $date = self::lastVisitAt($user);

        if ($date === null) {
            return null;
        }

        return (int) floor((time() - strtotime($date . ' UTC')) / 86400);
    }

    /**
     * Diz se o usuário está sem acessar há pelo menos N dias (nunca acessou também conta).
     *
     * @param int $days Dias.
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return bool
     */
    public static function isInactiveFor($days, $user = null)
    {
        $since = self::daysSinceLastVisit($user);

        return $since === null || $since >= (int) $days;
    }

    /* =================================================================
     * Catálogo de grupos (#__usergroups)
     * ================================================================= */

    /**
     * Todos os grupos em ordem de árvore, indexados pelo id.
     *
     * @return array<int, stdClass> Cada grupo: id, parent_id, lft, rgt, title, level, path ('Public > Registered > ...').
     */
    public static function allGroups()
    {
        if (self::$catalog !== null) {
            return self::$catalog;
        }

        $loader = function () {
            $rows = OrmTables::table(self::TABLE_GROUPS, self::ormOptions())
                ->select(['id', 'parent_id', 'lft', 'rgt', 'title'])
                ->orderBy('lft')
                ->get();

            return self::buildCatalog($rows);
        };

        if (self::$cacheSeconds > 0 && self::hasHelper('CacheHelper')) {
            self::$catalog = CacheHelper::remember('user_helper:groups', self::$cacheSeconds, $loader);
        } else {
            self::$catalog = $loader();
        }

        return self::$catalog;
    }

    /**
     * Um grupo por id, nome ou apelido. null se não existir; se o nome se repetir em pais diferentes, devolve o primeiro da árvore.
     *
     * @param int|string|array<int|string, mixed> $group Grupo: id, nome (title), apelido, ou lista misturando os três.
     * @return stdClass|null Ver allGroups().
     */
    public static function group($group)
    {
        $ids = self::resolveGroupIds($group);

        if (!$ids) {
            return null;
        }

        $catalog = self::allGroups();

        return isset($catalog[$ids[0]]) ? $catalog[$ids[0]] : null;
    }

    /**
     * Diz se o grupo existe.
     *
     * @param int|string|array<int|string, mixed> $group Grupo: id, nome (title), apelido, ou lista misturando os três.
     * @return bool
     */
    public static function groupExists($group)
    {
        return self::resolveGroupIds($group, false) !== [];
    }

    /**
     * Id de um grupo pelo id, nome ou apelido (0 se não existir).
     *
     * @param int|string|array<int|string, mixed> $group Grupo: id, nome (title), apelido, ou lista misturando os três.
     * @return int
     */
    public static function groupId($group)
    {
        $ids = self::resolveGroupIds($group);

        return $ids ? $ids[0] : 0;
    }

    /**
     * Ids a partir de id, nome, apelido ou lista misturando os três. Ids inexistentes e nomes desconhecidos são descartados.
     *
     * @param int|string|array<int|string, mixed> $group Grupo: id, nome (title), apelido, ou lista misturando os três.
     * @return int[]
     */
    public static function groupIds($groups)
    {
        return self::resolveGroupIds($groups);
    }

    /**
     * Nome (title) do grupo pelo id.
     *
     * @param int $groupId Id do grupo.
     * @param string $default Valor se não existir.
     * @return string
     */
    public static function groupTitle($groupId, $default = '')
    {
        $catalog = self::allGroups();
        $groupId = (int) $groupId;

        return isset($catalog[$groupId]) ? $catalog[$groupId]->title : $default;
    }

    /**
     * [id => nome] dos ids informados (ids inexistentes ficam de fora).
     *
     * @param int[] $groupIds Ids dos grupos.
     * @return array<int, string>
     */
    public static function groupTitles(array $groupIds)
    {
        $catalog = self::allGroups();
        $titles = [];

        foreach (self::intList($groupIds) as $id) {
            if (isset($catalog[$id])) {
                $titles[$id] = $catalog[$id]->title;
            }
        }

        return $titles;
    }

    /**
     * Caminho do grupo na árvore: 'Public > Registered > Gerentes'. '' se não existir.
     *
     * @param int|string|array<int|string, mixed> $group Grupo: id, nome (title), apelido, ou lista misturando os três.
     * @param string $separator Separador entre os níveis.
     * @return string
     */
    public static function groupPath($group, $separator = ' > ')
    {
        $node = self::group($group);

        if (!$node) {
            return '';
        }

        return implode($separator, array_map(function ($ancestor) {
            return $ancestor->title;
        }, array_merge(self::groupAncestors($node->id), [$node])));
    }

    /**
     * Grupo pai.
     *
     * @param int|string|array<int|string, mixed> $group Grupo: id, nome (title), apelido, ou lista misturando os três.
     * @return stdClass|null Ver allGroups(); null se não houver.
     */
    public static function groupParent($group)
    {
        $node = self::group($group);
        $catalog = self::allGroups();

        return $node && isset($catalog[(int) $node->parent_id]) ? $catalog[(int) $node->parent_id] : null;
    }

    /**
     * Grupos acima, do topo até o pai imediato.
     *
     * @param int|string|array<int|string, mixed> $group Grupo: id, nome (title), apelido, ou lista misturando os três.
     * @return array<int, stdClass> Ver allGroups().
     */
    public static function groupAncestors($group)
    {
        $node = self::group($group);

        if (!$node) {
            return [];
        }

        $ancestors = [];

        foreach (self::allGroups() as $candidate) {
            if ($candidate->lft < $node->lft && $candidate->rgt > $node->rgt) {
                $ancestors[] = $candidate;
            }
        }

        return $ancestors;
    }

    /**
     * Filhos diretos do grupo.
     *
     * @param int|string|array<int|string, mixed> $group Grupo: id, nome (title), apelido, ou lista misturando os três.
     * @return array<int, stdClass> Ver allGroups().
     */
    public static function groupChildren($group)
    {
        $node = self::group($group);

        if (!$node) {
            return [];
        }

        return array_values(array_filter(self::allGroups(), function ($candidate) use ($node) {
            return (int) $candidate->parent_id === (int) $node->id;
        }));
    }

    /**
     * Todos os grupos abaixo (filhos, netos...).
     *
     * @param int|string|array<int|string, mixed> $group Grupo: id, nome (title), apelido, ou lista misturando os três.
     * @param bool $includeSelf true inclui o próprio grupo.
     * @return array<int, stdClass> Ver allGroups().
     */
    public static function groupDescendants($group, $includeSelf = false)
    {
        $node = self::group($group);

        if (!$node) {
            return [];
        }

        return array_values(array_filter(self::allGroups(), function ($candidate) use ($node, $includeSelf) {
            if ($includeSelf && (int) $candidate->id === (int) $node->id) {
                return true;
            }

            return $candidate->lft > $node->lft && $candidate->rgt < $node->rgt;
        }));
    }

    /**
     * Diz se o grupo está abaixo do outro na árvore (em qualquer nível).
     *
     * @param int|string $group Grupo filho (id, nome ou apelido).
     * @param int|string $parent Grupo pai (id, nome ou apelido).
     * @return bool
     */
    public static function isGroupChildOf($group, $parent)
    {
        $node = self::group($group);
        $parentNode = self::group($parent);

        return $node && $parentNode && $node->lft > $parentNode->lft && $node->rgt < $parentNode->rgt;
    }

    /**
     * Árvore aninhada de grupos.
     *
     * @param int|string|null $rootGroup Grupo raiz; null devolve a árvore toda.
     * @return array<int, stdClass> Nós: id, parent_id, title, level, path e children (nós filhos).
     */
    public static function groupTree($rootGroup = null)
    {
        $catalog = self::allGroups();
        $nodes = [];

        foreach ($catalog as $id => $group) {
            $nodes[$id] = (object) [
                'id' => $group->id,
                'parent_id' => $group->parent_id,
                'title' => $group->title,
                'level' => $group->level,
                'path' => $group->path,
                'children' => [],
            ];
        }

        $roots = [];

        foreach ($nodes as $id => $node) {
            if (isset($nodes[$node->parent_id])) {
                $nodes[$node->parent_id]->children[] = $node;
            } else {
                $roots[] = $node;
            }
        }

        if ($rootGroup !== null) {
            $rootId = self::groupId($rootGroup);

            return isset($nodes[$rootId]) ? [$nodes[$rootId]] : [];
        }

        return $roots;
    }

    /**
     * [id => '— — Gerentes'] para <select>, já em ordem de árvore e com recuo por nível.
     *
     * @param string $indent Texto repetido por nível.
     * @param int|string|null $rootGroup Grupo raiz (inclusive); null mostra todos.
     * @return array<int, string>
     */
    public static function groupOptions($indent = '— ', $rootGroup = null)
    {
        $groups = $rootGroup !== null ? self::groupDescendants($rootGroup, true) : array_values(self::allGroups());
        $baseLevel = $groups ? $groups[0]->level : 0;
        $options = [];

        foreach ($groups as $group) {
            $options[$group->id] = str_repeat($indent, max(0, $group->level - $baseLevel)) . $group->title;
        }

        return $options;
    }

    /* =================================================================
     * Grupos do usuário
     * ================================================================= */

    /**
     * Ids dos grupos do usuário.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @param bool $inherited true (padrão) inclui os grupos pai, como no ACL do Joomla.
     * @return int[]
     */
    public static function userGroupIds($user = null, $inherited = true)
    {
        $userId = self::id($user);

        if ($userId <= 0) {
            return [];
        }

        $key = 'groups:' . $userId . ':' . ($inherited ? 1 : 0);

        if (array_key_exists($key, self::$memo)) {
            return self::$memo[$key];
        }

        $direct = self::directGroupIds($userId, $user);
        $ids = $inherited ? self::expandAncestors($direct) : $direct;

        sort($ids);

        return self::$memo[$key] = $ids;
    }

    /**
     * [id => nome] dos grupos do usuário.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @param bool $inherited true (padrão) inclui os grupos pai.
     * @return array<int, string>
     */
    public static function groups($user = null, $inherited = true)
    {
        return self::groupTitles(self::userGroupIds($user, $inherited));
    }

    /**
     * Nomes dos grupos do usuário: ['Gerentes', 'TI'].
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @param bool $inherited true (padrão) inclui os grupos pai.
     * @return string[]
     */
    public static function groupNames($user = null, $inherited = true)
    {
        return array_values(self::groups($user, $inherited));
    }

    /**
     * Grupos do usuário em ordem de árvore, indicando se foi colocado neles ou só herda.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return array<int, stdClass> Cada item: id, title, path, level, direct (bool).
     */
    public static function groupsDetailed($user = null)
    {
        $catalog = self::allGroups();
        $direct = self::userGroupIds($user, false);
        $list = [];

        foreach (self::userGroupIds($user, true) as $id) {
            if (!isset($catalog[$id])) {
                continue;
            }

            $list[] = (object) [
                'id' => $id,
                'title' => $catalog[$id]->title,
                'path' => $catalog[$id]->path,
                'level' => $catalog[$id]->level,
                'direct' => in_array($id, $direct, true),
            ];
        }

        usort($list, function ($a, $b) use ($catalog) {
            return $catalog[$a->id]->lft <=> $catalog[$b->id]->lft;
        });

        return $list;
    }

    /**
     * Diz se o usuário pertence ao grupo, com herança (lista = qualquer um deles). Nome inexistente nunca libera acesso.
     *
     * @param int|string|array<int|string, mixed> $group Grupo: id, nome (title), apelido, ou lista misturando os três.
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return bool
     *
     * @example UserHelper::inGroup('Gerentes');
     */
    public static function inGroup($group, $user = null)
    {
        return self::matchesAny($group, self::userGroupIds($user, true));
    }

    /**
     * Como inGroup(), mas só os grupos em que o usuário foi colocado, sem herança.
     *
     * @param int|string|array<int|string, mixed> $group Grupo: id, nome (title), apelido, ou lista misturando os três.
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return bool
     */
    public static function inGroupDirect($group, $user = null)
    {
        return self::matchesAny($group, self::userGroupIds($user, false));
    }

    /**
     * Inverso de inGroup().
     *
     * @param int|string|array<int|string, mixed> $group Grupo: id, nome (title), apelido, ou lista misturando os três.
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return bool
     */
    public static function notInGroup($group, $user = null)
    {
        return !self::inGroup($group, $user);
    }

    /**
     * Diz se o usuário pertence a pelo menos um dos grupos.
     *
     * @param array<int|string, mixed> $groups Lista de grupos (id, nome ou apelido).
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return bool
     */
    public static function inAnyGroup(array $groups, $user = null)
    {
        return self::matchesAny($groups, self::userGroupIds($user, true));
    }

    /**
     * Diz se o usuário pertence a todos os grupos. Cada item é avaliado sozinho: apelido com vários grupos conta como "qualquer um deles". Lista vazia devolve false.
     *
     * @param array<int|string, mixed> $groups Lista de grupos (id, nome ou apelido).
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return bool
     */
    public static function inAllGroups(array $groups, $user = null)
    {
        if (!$groups) {
            return false;
        }

        $userGroups = self::userGroupIds($user, true);

        foreach ($groups as $group) {
            if (!self::matchesAny($group, $userGroups)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Diz se o usuário é membro do grupo ou de qualquer subgrupo dele.
     *
     * @param int|string|array<int|string, mixed> $group Grupo: id, nome (title), apelido, ou lista misturando os três.
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return bool
     */
    public static function inGroupOrDescendants($group, $user = null)
    {
        $ids = self::expandDescendants(self::resolveGroupIds($group));

        return (bool) array_intersect($ids, self::userGroupIds($user, false));
    }

    /**
     * Quais dos grupos informados o usuário tem: ['Gerentes' => true, 'TI' => false].
     *
     * @param array<int|string, mixed> $groups Lista de grupos, ou rótulo => grupo.
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return array<string, bool>
     */
    public static function groupMatrix(array $groups, $user = null)
    {
        $userGroups = self::userGroupIds($user, true);
        $matrix = [];

        foreach ($groups as $label => $group) {
            $key = is_int($label) ? (is_scalar($group) ? (string) $group : (string) $label) : $label;
            $matrix[$key] = self::matchesAny($group, $userGroups);
        }

        return $matrix;
    }

    /**
     * Executa $then se o usuário estiver no grupo; senão $else (opcional). Devolve o retorno do callback executado (ou null).
     *
     * @param int|string|array<int|string, mixed> $group Grupo: id, nome (title), apelido, ou lista misturando os três.
     * @param callable(mixed $user): mixed $then Executado se estiver no grupo; recebe o usuário.
     * @param callable(mixed $user): mixed|null $else Executado se não estiver.
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return mixed
     */
    public static function whenInGroup($group, callable $then, $else = null, $user = null)
    {
        self::assertOptionalCallable($else, __METHOD__, 3, 'else');

        if (self::inGroup($group, $user)) {
            return $then(self::current($user));
        }

        return $else ? $else(self::current($user)) : null;
    }

    /**
     * Valor do primeiro grupo do mapa em que o usuário estiver (valores Closure são executados).
     *
     * @param array<int|string, mixed> $map Mapa grupo => valor, em ordem de prioridade.
     * @param mixed $default Valor se nenhum bater (Closure é executada).
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return mixed
     *
     * @example UserHelper::valueByGroup(['Diretoria' => 100000, 'Gerentes' => 20000], 1000);
     */
    public static function valueByGroup(array $map, $default = null, $user = null)
    {
        $userGroups = self::userGroupIds($user, true);

        foreach ($map as $group => $value) {
            if (self::matchesAny($group, $userGroups)) {
                return $value instanceof Closure ? $value() : $value;
            }
        }

        return $default instanceof Closure ? $default() : $default;
    }

    /**
     * Barra quem não está em nenhum dos grupos. Usa o fluxo do PermissionHelper (log, auditoria, JSON ou redirect); sem ele lança RuntimeException 403.
     *
     * @param int|string|array<int|string, mixed> $group Grupo: id, nome (title), apelido, ou lista misturando os três.
     * @param string $message Mensagem da negação.
     * @param string|null $redirect URL de redirecionamento ao negar (ver PermissionHelper).
     * @param array<string, mixed> $context Dados extras para o log/auditoria.
     * @return mixed true se permitido; com o PermissionHelper, o retorno dele (false se negou).
     * @throws RuntimeException Código 403, sem o PermissionHelper.
     */
    public static function requireGroup($groups, $message = 'Você não possui permissão para esta operação.', $redirect = null, array $context = [])
    {
        $context = array_merge(['required_groups' => (array) $groups], $context);

        if (self::hasHelper('PermissionHelper')) {
            return PermissionHelper::requireCallback(function () use ($groups) {
                return UserHelper::inGroup($groups);
            }, $message, $redirect, $context);
        }

        if (!self::inGroup($groups)) {
            self::log('Acesso negado por grupo.', $context);

            throw new RuntimeException($message, 403);
        }

        return true;
    }

    /**
     * Barra quem não está em todos os grupos (como requireGroup()).
     *
     * @param array<int|string, mixed> $groups Lista de grupos.
     * @param string $message Mensagem da negação.
     * @param string|null $redirect URL de redirecionamento ao negar (ver PermissionHelper).
     * @param array<string, mixed> $context Dados extras para o log/auditoria.
     * @return mixed Ver requireGroup().
     * @throws RuntimeException Código 403, sem o PermissionHelper.
     */
    public static function requireAllGroups(array $groups, $message = 'Você não possui todas as permissões necessárias para esta operação.', $redirect = null, array $context = [])
    {
        $context = array_merge(['required_groups' => $groups, 'mode' => 'all'], $context);

        if (self::hasHelper('PermissionHelper')) {
            return PermissionHelper::requireCallback(function () use ($groups) {
                return UserHelper::inAllGroups($groups);
            }, $message, $redirect, $context);
        }

        if (!self::inAllGroups($groups)) {
            self::log('Acesso negado por grupo.', $context);

            throw new RuntimeException($message, 403);
        }

        return true;
    }

    /* =================================================================
     * Membros de um grupo
     * ================================================================= */

    /**
     * Usuários do grupo (sem dados sensíveis).
     *
     * @param int|string|array<int|string, mixed> $group Grupo: id, nome (title), apelido, ou lista misturando os três.
     * @param array<string, mixed> $options Opções: 'descendants' (bool, inclui subgrupos), 'blocked' (false = só ativos (padrão), true = só bloqueados, null = todos), 'limit' (int), 'page' e 'per_page' (int).
     * @return array<int|string, mixed> Lista de stdClass (ver find()) ou, com 'page', o resultado paginado.
     */
    public static function usersInGroup($group, array $options = [])
    {
        $filters = [
            'group' => $group,
            'descendants' => !empty($options['descendants']),
            'blocked' => array_key_exists('blocked', $options) ? $options['blocked'] : false,
        ];

        if (!empty($options['limit'])) {
            $filters['limit'] = (int) $options['limit'];
        }

        if (!empty($options['page'])) {
            $filters['page'] = (int) $options['page'];
            $filters['per_page'] = isset($options['per_page']) ? (int) $options['per_page'] : 20;
        }

        return self::users($filters);
    }

    /**
     * Ids dos usuários do grupo.
     *
     * @param int|string|array<int|string, mixed> $group Grupo: id, nome (title), apelido, ou lista misturando os três.
     * @param bool $descendants true inclui membros dos subgrupos.
     * @param bool $onlyActive true (padrão) ignora bloqueados.
     * @return int[]
     */
    public static function userIdsInGroup($group, $descendants = false, $onlyActive = true)
    {
        return array_map(function ($user) {
            return (int) $user->id;
        }, self::usersInGroup($group, ['descendants' => $descendants, 'blocked' => $onlyActive ? false : null]));
    }

    /**
     * Quantidade de usuários do grupo.
     *
     * @param int|string|array<int|string, mixed> $group Grupo: id, nome (title), apelido, ou lista misturando os três.
     * @param bool $descendants true inclui membros dos subgrupos.
     * @param bool $onlyActive true (padrão) ignora bloqueados.
     * @return int
     */
    public static function countUsersInGroup($group, $descendants = false, $onlyActive = true)
    {
        $groupIds = self::resolveGroupIds($group);

        if ($descendants) {
            $groupIds = self::expandDescendants($groupIds);
        }

        $userIds = self::userIdsForGroupIds($groupIds);

        if (!$userIds) {
            return 0;
        }

        $query = self::usersTable()->whereIn('id', $userIds);

        if ($onlyActive) {
            $query->where('block', 0);
        }

        return $query->count();
    }

    /**
     * [user_id => e-mail] dos membros ativos com e-mail válido (para disparos de e-mail).
     *
     * @param int|string|array<int|string, mixed> $group Grupo: id, nome (title), apelido, ou lista misturando os três.
     * @param bool $descendants true inclui membros dos subgrupos.
     * @return array<int, string>
     */
    public static function emailsInGroup($group, $descendants = false)
    {
        $emails = [];

        foreach (self::usersInGroup($group, ['descendants' => $descendants]) as $user) {
            if (filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
                $emails[(int) $user->id] = $user->email;
            }
        }

        return $emails;
    }

    /**
     * [group_id => total de membros] de todos os grupos (dashboard).
     *
     * @param bool $onlyActive true (padrão) conta só usuários ativos.
     * @return array<int, int>
     */
    public static function groupMemberCounts($onlyActive = true)
    {
        $sql = 'SELECT m.group_id, COUNT(DISTINCT m.user_id) AS total'
            . ' FROM ' . self::TABLE_MAP . ' m'
            . ' INNER JOIN ' . self::TABLE_USERS . ' u ON u.id = m.user_id'
            . ($onlyActive ? ' WHERE u.block = 0' : '')
            . ' GROUP BY m.group_id';

        $counts = array_fill_keys(array_keys(self::allGroups()), 0);

        foreach (OrmTables::raw($sql, [], self::ormOptions()) as $row) {
            $counts[(int) $row->group_id] = (int) $row->total;
        }

        return $counts;
    }

    /* =================================================================
     * Alterar grupos (escreve em #__user_usergroup_map)
     * ================================================================= */

    /**
     * Coloca o usuário nos grupos. Usa o JUserHelper quando existe (mantém a sessão do Joomla em dia) e registra auditoria.
     *
     * @param int|string|object|array<string, mixed> $user Usuário (ver id()); precisa existir.
     * @param int|string|array<int|string, mixed> $groups Grupos (id, nome, apelido ou lista); nome desconhecido lança exceção.
     * @return int[] Ids efetivamente adicionados.
     * @throws InvalidArgumentException Se o usuário ou algum grupo não existir.
     */
    public static function addToGroup($user, $groups)
    {
        $userId = self::requireUserId($user);
        $groupIds = self::resolveGroupIds($groups, true, true);
        $current = self::directGroupIds($userId, null, true);
        $added = [];

        foreach (array_diff($groupIds, $current) as $groupId) {
            if (class_exists('JUserHelper')) {
                JUserHelper::addUserToGroup($userId, $groupId);
            } else {
                self::mapTable()->create(['user_id' => $userId, 'group_id' => $groupId]);
            }

            $added[] = (int) $groupId;
        }

        self::forgetUser($userId);
        self::audit('user.group.add', $userId, ['groups' => $added]);

        return array_values($added);
    }

    /**
     * Tira o usuário dos grupos em que foi colocado. Não deixa o usuário sem nenhum grupo.
     *
     * @param int|string|object|array<string, mixed> $user Usuário (ver id()); precisa existir.
     * @param int|string|array<int|string, mixed> $groups Grupos (id, nome, apelido ou lista).
     * @return int[] Ids removidos.
     * @throws LogicException Se o usuário ficaria sem nenhum grupo.
     * @throws InvalidArgumentException Se o usuário ou algum grupo não existir.
     */
    public static function removeFromGroup($user, $groups)
    {
        $userId = self::requireUserId($user);
        $groupIds = self::resolveGroupIds($groups, true, true);
        $current = self::directGroupIds($userId, null, true);
        $removed = array_values(array_intersect($groupIds, $current));

        if (count($removed) === count($current) && $removed) {
            throw new LogicException('O usuário não pode ficar sem nenhum grupo.');
        }

        foreach ($removed as $groupId) {
            if (class_exists('JUserHelper')) {
                JUserHelper::removeUserFromGroup($userId, $groupId);
            } else {
                self::mapTable()->where('user_id', $userId)->where('group_id', (int) $groupId)->deleteWhere();
            }
        }

        self::forgetUser($userId);
        self::audit('user.group.remove', $userId, ['groups' => $removed]);

        return $removed;
    }

    /**
     * Deixa o usuário exatamente nos grupos informados.
     *
     * @param int|string|object|array<string, mixed> $user Usuário (ver id()); precisa existir.
     * @param int|string|array<int|string, mixed> $groups Grupos finais (ao menos um).
     * @return array{added: int[], removed: int[]}
     * @throws LogicException Se nenhum grupo for informado.
     * @throws InvalidArgumentException Se o usuário ou algum grupo não existir.
     */
    public static function syncGroups($user, $groups)
    {
        $userId = self::requireUserId($user);
        $target = self::resolveGroupIds($groups, true, true);

        if (!$target) {
            throw new LogicException('Informe ao menos um grupo válido.');
        }

        $current = self::directGroupIds($userId, null, true);
        $added = self::addToGroup($userId, array_values(array_diff($target, $current)));
        $toRemove = array_values(array_diff($current, $target));
        $removed = $toRemove ? self::removeFromGroup($userId, $toRemove) : [];

        return ['added' => $added, 'removed' => $removed];
    }

    /* =================================================================
     * Perfil e dados pessoais
     * ================================================================= */

    /**
     * Dados pessoais (sexo, data_nascimento, cpf, central, singular, estado, pa...) sem campos sensíveis. [] quando não houver.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return array<string, mixed>
     */
    public static function dadosPessoais($user = null)
    {
        $userId = self::id($user);

        if ($userId <= 0) {
            return [];
        }

        $key = 'dados:' . $userId;

        if (array_key_exists($key, self::$memo)) {
            return self::$memo[$key];
        }

        $data = null;

        try {
            if (self::$dadosPessoaisResolver !== null) {
                $data = call_user_func(self::$dadosPessoaisResolver, $userId);
            } elseif (self::isCurrent($userId) && class_exists('JFactory') && method_exists('JFactory', 'getDadosPessoais')) {
                $data = JFactory::getDadosPessoais();
            }
        } catch (Throwable $error) {
            self::log('Falha ao carregar dados pessoais.', ['user_id' => $userId, 'erro' => $error->getMessage()], 'error');
        }

        $data = is_object($data) ? get_object_vars($data) : (is_array($data) ? $data : []);

        foreach (self::SENSITIVE_FIELDS as $field) {
            unset($data[$field]);
        }

        return self::$memo[$key] = $data;
    }

    /**
     * Um campo do perfil: dados pessoais primeiro, depois #__users. Campos sensíveis devolvem $default.
     *
     * @param string $field Nome do campo. Ex.: 'cpf', 'email'.
     * @param mixed $default Valor se vazio ou inexistente.
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return mixed
     */
    public static function get($field, $default = null, $user = null)
    {
        if (in_array($field, self::SENSITIVE_FIELDS, true)) {
            return $default;
        }

        $dados = self::dadosPessoais($user);

        if (array_key_exists($field, $dados) && $dados[$field] !== null && $dados[$field] !== '') {
            return $dados[$field];
        }

        $row = self::row($user);

        return $row && isset($row->$field) ? $row->$field : $default;
    }

    /**
     * Nome do usuário como está cadastrado.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return string
     */
    public static function name($user = null)
    {
        return (string) self::get('name', '', $user);
    }

    /**
     * Nome formatado: 'MARIA DA SILVA SOUZA' vira 'Maria da Silva Souza'.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return string
     */
    public static function displayName($user = null)
    {
        return self::formatName(self::name($user));
    }

    /**
     * Primeiro nome.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return string
     */
    public static function firstName($user = null)
    {
        $parts = preg_split('/\s+/u', trim(self::displayName($user)));

        return $parts && $parts[0] !== '' ? $parts[0] : '';
    }

    /**
     * Último nome ('' se o nome tiver uma palavra só).
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return string
     */
    public static function lastName($user = null)
    {
        $parts = preg_split('/\s+/u', trim(self::displayName($user)));

        return count($parts) > 1 ? end($parts) : '';
    }

    /**
     * Primeiro e último nome: 'Maria Souza'.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return string
     */
    public static function shortName($user = null)
    {
        $last = self::lastName($user);

        return trim(self::firstName($user) . ($last !== '' ? ' ' . $last : ''));
    }

    /**
     * Iniciais do nome (ignora da, de, do, das, dos, e).
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @param int $max Máximo de letras (padrão 2).
     * @return string
     */
    public static function initials($user = null, $max = 2)
    {
        $words = array_values(array_filter(preg_split('/\s+/u', trim(self::name($user))), function ($word) {
            return $word !== '' && !in_array(mb_strtolower($word), ['da', 'de', 'do', 'das', 'dos', 'e'], true);
        }));

        if (!$words) {
            return '';
        }

        $picked = count($words) > $max && $max > 1
            ? array_merge(array_slice($words, 0, $max - 1), [end($words)])
            : array_slice($words, 0, max(1, (int) $max));

        return mb_strtoupper(implode('', array_map(function ($word) {
            return mb_substr($word, 0, 1);
        }, $picked)));
    }

    /**
     * Username.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return string
     */
    public static function username($user = null)
    {
        return (string) self::get('username', '', $user);
    }

    /**
     * E-mail.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return string
     */
    public static function email($user = null)
    {
        return (string) self::get('email', '', $user);
    }

    /**
     * Domínio do e-mail em minúsculas ('' se não houver).
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return string
     */
    public static function emailDomain($user = null)
    {
        $email = self::email($user);
        $at = strrpos($email, '@');

        return $at === false ? '' : strtolower(substr($email, $at + 1));
    }

    /**
     * CPF do usuário (dados pessoais), preenchido com zeros até 11 dígitos; '' se não houver.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @param bool $formatted true (padrão) devolve '123.456.789-09'; false só dígitos.
     * @return string
     */
    public static function cpf($user = null, $formatted = true)
    {
        $cpf = preg_replace('/\D+/', '', (string) self::get('cpf', '', $user));

        if ($cpf === '') {
            return '';
        }

        $cpf = str_pad($cpf, 11, '0', STR_PAD_LEFT);

        return $formatted ? preg_replace('/^(\d{3})(\d{3})(\d{3})(\d{2})$/', '$1.$2.$3-$4', $cpf) : $cpf;
    }

    /**
     * CPF mascarado (LGPD): '***.456.789-**'.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return string
     */
    public static function cpfMasked($user = null)
    {
        return self::maskCpf(self::cpf($user, false));
    }

    /**
     * E-mail mascarado (LGPD): 'ma*********@dominio.com'.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return string
     */
    public static function emailMasked($user = null)
    {
        return self::maskEmail(self::email($user));
    }

    /**
     * Sexo: 'M', 'F' ou ''.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return string
     */
    public static function gender($user = null)
    {
        $value = strtoupper(substr(trim((string) self::get('sexo', '', $user)), 0, 1));

        return in_array($value, ['M', 'F'], true) ? $value : '';
    }

    /**
     * Sexo por extenso: 'Masculino', 'Feminino' ou 'Não informado'.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return string
     */
    public static function genderLabel($user = null)
    {
        $labels = ['M' => 'Masculino', 'F' => 'Feminino'];
        $gender = self::gender($user);

        return isset($labels[$gender]) ? $labels[$gender] : 'Não informado';
    }

    /**
     * Saudação concordando com o sexo: 'Bem-vindo, Maria' / 'Bem-vinda, Maria'.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @param string $male Palavra para sexo masculino.
     * @param string $female Palavra para sexo feminino.
     * @param string $neutral Palavra se não houver sexo informado.
     * @return string
     */
    public static function greeting($user = null, $male = 'Bem-vindo', $female = 'Bem-vinda', $neutral = 'Boas-vindas')
    {
        $gender = self::gender($user);
        $word = $gender === 'M' ? $male : ($gender === 'F' ? $female : $neutral);

        return $word . ', ' . self::firstName($user);
    }

    /**
     * Saudação pelo horário no fuso do usuário: 'Bom dia, Maria', 'Boa tarde...', 'Boa noite...'.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return string
     */
    public static function timeGreeting($user = null)
    {
        try {
            $now = new DateTime('now', new DateTimeZone(self::timezone($user)));
        } catch (Throwable $error) {
            $now = new DateTime('now');
        }

        $hour = (int) $now->format('G');
        $word = $hour < 12 ? 'Bom dia' : ($hour < 18 ? 'Boa tarde' : 'Boa noite');
        $name = self::firstName($user);

        return $name !== '' ? $word . ', ' . $name : $word;
    }

    /**
     * Data de nascimento ('AAAA-MM-DD'), ou null.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return string|null
     */
    public static function birthDate($user = null)
    {
        $date = trim((string) self::get('data_nascimento', '', $user));

        return preg_match('/^\d{4}-\d{2}-\d{2}/', $date) && strpos($date, '0000') !== 0 ? substr($date, 0, 10) : null;
    }

    /**
     * Idade em anos, ou null.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return int|null
     */
    public static function age($user = null)
    {
        $birth = self::birthDate($user);

        if ($birth === null) {
            return null;
        }

        return (int) (new DateTime($birth))->diff(new DateTime('today'))->y;
    }

    /**
     * Diz se hoje é o aniversário do usuário.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return bool
     */
    public static function isBirthdayToday($user = null)
    {
        $birth = self::birthDate($user);

        return $birth !== null && substr($birth, 5) === date('m-d');
    }

    /**
     * Diz se o aniversário é no mês.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @param int|null $month Mês de 1 a 12; null usa o mês atual.
     * @return bool
     */
    public static function isBirthdayMonth($user = null, $month = null)
    {
        $birth = self::birthDate($user);
        $month = $month === null ? (int) date('n') : (int) $month;

        return $birth !== null && (int) substr($birth, 5, 2) === $month;
    }

    /**
     * Dias até o próximo aniversário (0 = hoje); null sem data de nascimento. 29/02 em ano não bissexto vale 01/03.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return int|null
     */
    public static function daysUntilBirthday($user = null)
    {
        $birth = self::birthDate($user);

        if ($birth === null) {
            return null;
        }

        $today = new DateTime('today');
        $next = DateTime::createFromFormat('!Y-m-d', $today->format('Y') . substr($birth, 4));

        // 29/02 em ano não bissexto: comemora em 01/03.
        if ($next === false || $next->format('m-d') !== substr($birth, 5)) {
            $next = new DateTime($today->format('Y') . '-03-01');
        }

        if ($next < $today) {
            $next->modify('+1 year');
        }

        return (int) $today->diff($next)->days;
    }

    /* ---- Cooperativa (central / singular / PA / UF) ----------------- */

    /**
     * Dados da cooperativa do usuário (nulos quando vazios).
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return array{central: string|null, singular: string|null, pa: string|null, uf: string|null}
     */
    public static function cooperativa($user = null)
    {
        return [
            'central' => self::nullableString(self::get('central', null, $user)),
            'singular' => self::nullableString(self::get('singular', null, $user)),
            'pa' => self::nullableString(self::get('pa', null, $user)),
            'uf' => self::nullableString(self::get('estado', null, $user)),
        ];
    }

    /**
     * Código da central, ou null.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return string|null
     */
    public static function central($user = null)
    {
        return self::cooperativa($user)['central'];
    }

    /**
     * Código da singular, ou null.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return string|null
     */
    public static function singular($user = null)
    {
        return self::cooperativa($user)['singular'];
    }

    /**
     * Código do PA, ou null.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return string|null
     */
    public static function pa($user = null)
    {
        return self::cooperativa($user)['pa'];
    }

    /**
     * UF em maiúsculas, ou null.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return string|null
     */
    public static function uf($user = null)
    {
        $uf = self::cooperativa($user)['uf'];

        return $uf === null ? null : strtoupper($uf);
    }

    /**
     * Diz se a central do usuário é um dos códigos.
     *
     * @param int|string|array<int, int|string> $codes Código ou lista de códigos (zeros à esquerda são ignorados).
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return bool
     */
    public static function inCentral($codes, $user = null)
    {
        return self::codeIn(self::central($user), $codes);
    }

    /**
     * Diz se a singular do usuário é um dos códigos.
     *
     * @param int|string|array<int, int|string> $codes Código ou lista de códigos (zeros à esquerda são ignorados).
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return bool
     *
     * @example UserHelper::inSingular([300, 3001]);
     */
    public static function inSingular($codes, $user = null)
    {
        return self::codeIn(self::singular($user), $codes);
    }

    /**
     * Diz se o PA do usuário é um dos códigos.
     *
     * @param int|string|array<int, int|string> $codes Código ou lista de códigos (zeros à esquerda são ignorados).
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return bool
     */
    public static function inPa($codes, $user = null)
    {
        return self::codeIn(self::pa($user), $codes);
    }

    /**
     * Diz se a UF do usuário é uma das informadas.
     *
     * @param string|string[] $ufs UF ou lista de UFs.
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return bool
     */
    public static function inUf($ufs, $user = null)
    {
        $uf = self::uf($user);

        return $uf !== null && in_array($uf, array_map('strtoupper', (array) $ufs), true);
    }

    /* ---- Tipo do usuário (CCS / CENTRAL / SINGULAR / PA) ------------ */

    /**
     * Troca a lista de códigos de singular que identificam o CCS.
     *
     * @param int[] $codes Códigos.
     * @return void
     */
    public static function setCcsCodes(array $codes)
    {
        self::$ccsCodes = array_values(array_unique(array_map('intval', $codes)));
    }

    /**
     * Códigos de singular que identificam o CCS.
     *
     * @return int[]
     */
    public static function ccsCodes()
    {
        return self::$ccsCodes;
    }

    /**
     * Tipo do usuário pela singular e pelo PA: CCS (singular na lista do CCS), CENTRAL (1001 a 2999), PA (acima de 3000 com PA > 0), SINGULAR (acima de 3000 com PA = 0), OUTRO.
     *
     * Sem dados pessoais (visitante, cadastro incompleto) dá 'OUTRO'.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return string Uma das constantes TYPE_*.
     *
     * @example UserHelper::userType() === UserHelper::TYPE_PA;
     */
    public static function userType($user = null)
    {
        $coop = self::cooperativa($user);
        $singular = (int) $coop['singular'];
        $pa = (int) $coop['pa'];

        if (in_array($singular, self::$ccsCodes, true)) {
            return self::TYPE_CCS;
        }

        if ($singular > 1000 && $singular < 3000) {
            return self::TYPE_CENTRAL;
        }

        if ($singular > 3000) {
            return $pa > 0 ? self::TYPE_PA : self::TYPE_SINGULAR;
        }

        return self::TYPE_OUTRO;
    }

    /**
     * Tipo por extenso: 'Centro Cooperativo Sicoob', 'Cooperativa Central', 'Cooperativa Singular', 'Posto de Atendimento' ou 'Outro'.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return string
     */
    public static function userTypeLabel($user = null)
    {
        $labels = [
            self::TYPE_CCS => 'Centro Cooperativo Sicoob',
            self::TYPE_CENTRAL => 'Cooperativa Central',
            self::TYPE_SINGULAR => 'Cooperativa Singular',
            self::TYPE_PA => 'Posto de Atendimento',
            self::TYPE_OUTRO => 'Outro',
        ];

        return $labels[self::userType($user)];
    }

    /**
     * Diz se o usuário é de algum dos tipos.
     *
     * @param string|string[] $types Tipo ou lista (constantes TYPE_*). Ex.: ['CCS', 'CENTRAL'].
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return bool
     */
    public static function isType($types, $user = null)
    {
        return in_array(self::userType($user), array_map('strtoupper', (array) $types), true);
    }

    /**
     * Diz se o usuário é do CCS.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return bool
     */
    public static function isCcs($user = null)
    {
        return self::userType($user) === self::TYPE_CCS;
    }

    /**
     * Diz se o usuário é de uma cooperativa central.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return bool
     */
    public static function isCentral($user = null)
    {
        return self::userType($user) === self::TYPE_CENTRAL;
    }

    /**
     * Diz se o usuário está na sede da singular (PA = 0). Para incluir os PAs: isType(['SINGULAR', 'PA']).
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return bool
     */
    public static function isSingular($user = null)
    {
        return self::userType($user) === self::TYPE_SINGULAR;
    }

    /**
     * Diz se o usuário é de um posto de atendimento.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return bool
     */
    public static function isPa($user = null)
    {
        return self::userType($user) === self::TYPE_PA;
    }

    /**
     * Barra quem não é de um dos tipos, no mesmo fluxo de requireGroup().
     *
     * @param string|string[] $types Tipo ou lista (constantes TYPE_*).
     * @param string $message Mensagem da negação.
     * @param string|null $redirect URL de redirecionamento ao negar (ver PermissionHelper).
     * @param array<string, mixed> $context Dados extras para o log/auditoria.
     * @return mixed Ver requireGroup().
     *
     * @example UserHelper::requireType(['CCS', 'CENTRAL']);
     * @throws RuntimeException Código 403, sem o PermissionHelper.
     */
    public static function requireType($types, $message = 'Você não possui permissão para esta operação.', $redirect = null, array $context = [])
    {
        $context = array_merge(['required_types' => (array) $types], $context);

        if (self::hasHelper('PermissionHelper')) {
            return PermissionHelper::requireCallback(function () use ($types) {
                return UserHelper::isType($types);
            }, $message, $redirect, $context);
        }

        if (!self::isType($types)) {
            self::log('Acesso negado por tipo de usuário.', $context);

            throw new RuntimeException($message, 403);
        }

        return true;
    }

    /**
     * Tipo e códigos juntos, no formato do verificarTipoUsuario().
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return array{ROLE: string, ROLE_LABEL: string, CENTRAL: int, SINGULAR: int, PA: int, NOME: string}
     */
    public static function userTypeInfo($user = null)
    {
        $coop = self::cooperativa($user);

        return [
            'ROLE' => self::userType($user),
            'ROLE_LABEL' => self::userTypeLabel($user),
            'CENTRAL' => (int) $coop['central'],
            'SINGULAR' => (int) $coop['singular'],
            'PA' => (int) $coop['pa'],
            'NOME' => self::name($user),
        ];
    }

    /**
     * Limita a consulta aos dados da cooperativa do usuário. Só aplica as chaves informadas; se o usuário não tiver o código, a consulta não devolve nada (fail closed).
     *
     * @param OrmBase $query Consulta a restringir.
     * @param array<string, string> $columns Mapa chave => coluna. Chaves: 'central', 'singular', 'pa', 'uf'. Ex.: ['singular' => 'p.cod_singular'].
     * @param array<int, int|string> $bypassGroups Grupos que veem tudo. Ex.: ['Diretoria', 'TI'].
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return OrmBase A mesma consulta, restringida.
     *
     * @example UserHelper::scopeQuery($orm, ['singular' => 'p.cod_singular', 'pa' => 'p.cod_pa']);
     * @throws InvalidArgumentException Se uma chave de $columns for inválida.
     */
    public static function scopeQuery($query, array $columns, array $bypassGroups = [], $user = null)
    {
        if ($bypassGroups && self::inAnyGroup($bypassGroups, $user)) {
            return $query;
        }

        $coop = self::cooperativa($user);

        foreach ($columns as $key => $column) {
            if (!array_key_exists($key, $coop)) {
                throw new InvalidArgumentException('Chave de escopo inválida: ' . $key . ' (use central, singular, pa ou uf).');
            }

            if ($coop[$key] === null) {
                $query->whereRaw('1 = 0');

                continue;
            }

            $query->where($column, $coop[$key]);
        }

        return $query;
    }

    /* ---- Preferências (#__users.params) ----------------------------- */

    /**
     * Preferências do usuário (#__users.params, JSON decodificado). [] se não houver.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return array<string, mixed>
     */
    public static function params($user = null)
    {
        $userId = self::id($user);

        if ($userId <= 0) {
            return [];
        }

        $key = 'params:' . $userId;

        if (array_key_exists($key, self::$memo)) {
            return self::$memo[$key];
        }

        $raw = self::usersTable()->where('id', $userId)->value('params');
        $params = json_decode((string) $raw, true);

        return self::$memo[$key] = is_array($params) ? $params : [];
    }

    /**
     * Uma preferência do usuário.
     *
     * @param string $name Nome da preferência.
     * @param mixed $default Valor se vazia ou inexistente.
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return mixed
     */
    public static function param($name, $default = null, $user = null)
    {
        $params = self::params($user);

        return isset($params[$name]) && $params[$name] !== '' ? $params[$name] : $default;
    }

    /**
     * Fuso do usuário (preferência, depois o do Joomla); 'America/Sao_Paulo' se inválido.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return string
     */
    public static function timezone($user = null)
    {
        $timezone = self::param('timezone', null, $user);

        if (!$timezone && class_exists('JFactory')) {
            try {
                $timezone = JFactory::getConfig()->get('offset');
            } catch (Throwable $error) {
            }
        }

        return $timezone && in_array($timezone, timezone_identifiers_list(), true) ? $timezone : 'America/Sao_Paulo';
    }

    /**
     * Idioma do usuário (padrão 'pt-BR').
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return string
     */
    public static function language($user = null)
    {
        return self::param('language', 'pt-BR', $user) ?: 'pt-BR';
    }

    /* =================================================================
     * Saídas prontas
     * ================================================================= */

    /**
     * Perfil seguro, mesclando #__users com os dados pessoais. CPF e e-mail saem mascarados, salvo 'sensitive'.
     *
     * Chaves: id, nome, nome_curto, primeiro_nome, iniciais, username, email, cpf, sexo, data_nascimento, idade, aniversario_hoje, cooperativa, tipo, bloqueado, cadastrado_em, ultimo_acesso, timezone, idioma e (com 'groups') grupos.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @param array<string, mixed> $options Opções: 'groups' (bool, padrão true: inclui grupos com nome), 'sensitive' (bool, padrão false: CPF, e-mail e nascimento sem máscara), 'fields' (string[]: restringe às chaves informadas).
     * @return array<string, mixed>|null null se o usuário não existir.
     */
    public static function profile($user = null, array $options = [])
    {
        $row = self::row($user);

        if (!$row) {
            return null;
        }

        $sensitive = !empty($options['sensitive']);
        $birth = self::birthDate($row);

        $profile = [
            'id' => (int) $row->id,
            'nome' => self::displayName($row),
            'nome_curto' => self::shortName($row),
            'primeiro_nome' => self::firstName($row),
            'iniciais' => self::initials($row),
            'username' => $row->username,
            'email' => $sensitive ? $row->email : self::maskEmail($row->email),
            'cpf' => $sensitive ? self::cpf($row) : self::cpfMasked($row),
            'sexo' => self::gender($row) ?: null,
            'data_nascimento' => $sensitive ? $birth : null,
            'idade' => self::age($row),
            'aniversario_hoje' => self::isBirthdayToday($row),
            'cooperativa' => self::cooperativa($row),
            'tipo' => self::userType($row),
            'bloqueado' => (int) $row->block === 1,
            'cadastrado_em' => self::dateOrNull($row->registerDate),
            'ultimo_acesso' => self::dateOrNull($row->lastvisitDate),
            'timezone' => self::timezone($row),
            'idioma' => self::language($row),
        ];

        if (!array_key_exists('groups', $options) || $options['groups']) {
            $profile['grupos'] = array_map(function ($group) {
                return ['id' => $group->id, 'nome' => $group->title, 'direto' => $group->direct];
            }, self::groupsDetailed($row));
        }

        if (!empty($options['fields'])) {
            $profile = array_intersect_key($profile, array_flip((array) $options['fields']));
        }

        return $profile;
    }

    /**
     * Igual ao profile(), pensado para ApiResponseHelper::success().
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @param array<string, mixed> $options Mesmas opções de profile().
     * @return array<string, mixed>|null
     */
    public static function toApi($user = null, array $options = [])
    {
        return self::profile($user, $options);
    }

    /**
     * Contexto mínimo do usuário para LogHelper/AuditHelper.
     *
     * @param int|string|object|array<string, mixed>|null $user Usuário: null (logado), id, username, e-mail, JUser, objeto ou array com 'id'.
     * @return array{user_id: int|null, username: string|null, singular: string|null, pa: string|null, tipo: string|null, ip: string|null, user_agent: string|null}
     */
    public static function snapshot($user = null)
    {
        $userId = self::id($user);

        return [
            'user_id' => $userId ?: null,
            'username' => $userId ? self::username($userId) : null,
            'singular' => $userId ? self::singular($userId) : null,
            'pa' => $userId ? self::pa($userId) : null,
            'tipo' => $userId ? self::userType($userId) : null,
            'ip' => self::ip(),
            'user_agent' => isset($_SERVER['HTTP_USER_AGENT']) ? substr((string) $_SERVER['HTTP_USER_AGENT'], 0, 255) : null,
        ];
    }

    /**
     * IP do cliente (REMOTE_ADDR; proxies não são considerados confiáveis).
     *
     * @return string|null
     */
    public static function ip()
    {
        return isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : null;
    }

    /**
     * Remove campos sensíveis de qualquer usuário (JUser, objeto, array). Devolve só os campos de USER_FIELDS.
     *
     * @param object|array<string, mixed>|null $user Usuário.
     * @return stdClass|null null se $user for null.
     */
    public static function sanitize($user)
    {
        if ($user === null) {
            return null;
        }

        $data = is_object($user) ? get_object_vars($user) : (array) $user;
        $safe = new stdClass();

        foreach (self::USER_FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $safe->$field = $data[$field];
            }
        }

        return $safe;
    }

    /* =================================================================
     * Máscaras (LGPD)
     * ================================================================= */

    /**
     * Mascara o CPF (LGPD): '12345678909' vira '***.456.789-**'.
     *
     * @param string $cpf CPF com ou sem máscara.
     * @return string
     */
    public static function maskCpf($cpf)
    {
        $digits = preg_replace('/\D+/', '', (string) $cpf);

        if ($digits === '') {
            return '';
        }

        $digits = str_pad($digits, 11, '0', STR_PAD_LEFT);

        return '***.' . substr($digits, 3, 3) . '.' . substr($digits, 6, 3) . '-**';
    }

    /**
     * Mascara o e-mail (LGPD): 'maria.silva@dominio.com' vira 'ma*********@dominio.com'.
     *
     * @param string $email E-mail.
     * @return string
     */
    public static function maskEmail($email)
    {
        $email = trim((string) $email);
        $at = strrpos($email, '@');

        if ($at === false) {
            return $email === '' ? '' : str_repeat('*', mb_strlen($email));
        }

        $local = substr($email, 0, $at);
        $visible = mb_substr($local, 0, min(2, max(1, mb_strlen($local) - 1)));

        return $visible . str_repeat('*', max(1, mb_strlen($local) - mb_strlen($visible))) . substr($email, $at);
    }

    /**
     * Abrevia o nome (LGPD): 'Maria da Silva Souza' vira 'Maria da S. S.'.
     *
     * @param string $name Nome completo.
     * @return string
     */
    public static function maskName($name)
    {
        $parts = preg_split('/\s+/u', trim((string) $name));
        $small = ['da', 'de', 'do', 'das', 'dos', 'e'];

        foreach ($parts as $i => $part) {
            if ($i === 0 || in_array(mb_strtolower($part), $small, true)) {
                continue;
            }

            $parts[$i] = mb_substr($part, 0, 1) . '.';
        }

        return implode(' ', $parts);
    }

    /* =================================================================
     * Internos
     * ================================================================= */

    /*
     * Alguns helpers encerram o script fora do Joomla (defined('_JEXEC')
     * or die). Só deixa o autoload carregá-los dentro do Joomla.
     */
    // Substitui ?callable (PHP 7.1+) mantendo o TypeError para valor inválido.
    private static function assertOptionalCallable($value, $method, $position, $param)
    {
        if ($value !== null && !is_callable($value)) {
            throw new TypeError($method . '(): Argument #' . $position . ' ($' . $param . ') must be of type ?callable, ' . (is_object($value) ? get_class($value) : gettype($value)) . ' given');
        }
    }

    private static function hasHelper($class)
    {
        if (class_exists($class, false)) {
            return true;
        }

        return defined('_JEXEC') && class_exists($class);
    }

    private static function ormOptions(array $extra = [])
    {
        $options = array_merge(['timestamps' => false], $extra);

        if (self::$connection !== null) {
            $options['connection'] = self::$connection;
        }

        return $options;
    }

    private static function usersTable()
    {
        return OrmTables::table(self::TABLE_USERS, self::ormOptions());
    }

    private static function mapTable()
    {
        return OrmTables::table(self::TABLE_MAP, self::ormOptions(['primaryKey' => 'user_id']));
    }

    // Linha segura do usuário (aceita tudo que id() aceita).
    private static function row($user = null)
    {
        $userId = self::id($user);

        return $userId > 0 ? self::find($userId) : null;
    }

    private static function safeRow($row)
    {
        if (!$row) {
            return null;
        }

        $safe = self::sanitize($row);

        foreach (['id', 'block', 'sendEmail', 'requireReset'] as $intField) {
            if (isset($safe->$intField)) {
                $safe->$intField = (int) $safe->$intField;
            }
        }

        return $safe;
    }

    private static function buildCatalog(array $rows)
    {
        $catalog = [];

        foreach ($rows as $row) {
            $catalog[(int) $row->id] = (object) [
                'id' => (int) $row->id,
                'parent_id' => (int) $row->parent_id,
                'lft' => (int) $row->lft,
                'rgt' => (int) $row->rgt,
                'title' => (string) $row->title,
                'level' => 0,
                'path' => '',
            ];
        }

        foreach ($catalog as $group) {
            $titles = [];
            $level = 0;

            foreach ($catalog as $candidate) {
                if ($candidate->lft < $group->lft && $candidate->rgt > $group->rgt) {
                    $titles[] = $candidate->title;
                    $level++;
                }
            }

            // Os ancestrais já vêm em ordem de lft, do topo para baixo.
            $titles[] = $group->title;
            $group->level = $level;
            $group->path = implode(' > ', $titles);
        }

        return $catalog;
    }

    /*
     * Resolve id, nome, apelido ou lista para ids existentes.
     * $strict = true lança exceção para grupo desconhecido (usado nas
     * escritas, onde ignorar seria perigoso).
     */
    private static function resolveGroupIds($groups, $log = true, $strict = false, $depth = 0)
    {
        if ($depth > 5) {
            throw new LogicException('Apelidos de grupo em ciclo.');
        }

        $catalog = self::allGroups();
        $ids = [];

        foreach ((array) $groups as $group) {
            if (is_array($group)) {
                $ids = array_merge($ids, self::resolveGroupIds($group, $log, $strict, $depth + 1));

                continue;
            }

            if (is_object($group) && isset($group->id)) {
                $group = (int) $group->id;
            }

            if (is_int($group) || (is_string($group) && ctype_digit(trim($group)))) {
                $id = (int) $group;

                if (isset($catalog[$id])) {
                    $ids[] = $id;
                } else {
                    self::unknownGroup($group, $log, $strict);
                }

                continue;
            }

            $text = self::normalizeText($group);

            if ($text === '') {
                continue;
            }

            if (isset(self::$groupAliases[$text])) {
                $ids = array_merge($ids, self::resolveGroupIds(self::$groupAliases[$text], $log, $strict, $depth + 1));

                continue;
            }

            $found = false;

            foreach ($catalog as $id => $node) {
                if (self::normalizeText($node->title) === $text) {
                    $ids[] = $id;
                    $found = true;
                }
            }

            if (!$found) {
                self::unknownGroup($group, $log, $strict);
            }
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    private static function unknownGroup($group, $log, $strict)
    {
        if ($strict) {
            throw new InvalidArgumentException('Grupo não encontrado: ' . $group);
        }

        if ($log) {
            self::log('Grupo não encontrado ao verificar permissão.', ['grupo' => (string) $group]);
        }
    }

    private static function matchesAny($groups, array $userGroupIds)
    {
        if (!$userGroupIds) {
            return false;
        }

        return (bool) array_intersect(self::resolveGroupIds($groups), $userGroupIds);
    }

    /*
     * Grupos diretos. Para o usuário logado usa o JUser (já em sessão);
     * para os demais, ou com $fresh, lê a tabela de mapeamento.
     */
    private static function directGroupIds($userId, $user = null, $fresh = false)
    {
        if (!$fresh && $user === null && self::isCurrent($userId)) {
            $current = self::current();

            if ($current && !empty($current->groups) && is_array($current->groups)) {
                return self::intList($current->groups);
            }
        }

        if (!$fresh && is_object($user) && !empty($user->groups) && is_array($user->groups) && (int) $user->id === (int) $userId) {
            return self::intList($user->groups);
        }

        $ids = self::mapTable()->where('user_id', (int) $userId)->pluck('group_id');

        return self::intList($ids ?: []);
    }

    private static function userIdsForGroupIds(array $groupIds)
    {
        if (!$groupIds) {
            return [];
        }

        $ids = self::mapTable()->whereIn('group_id', $groupIds)->pluck('user_id');

        return self::intList($ids ?: []);
    }

    private static function expandAncestors(array $groupIds)
    {
        $catalog = self::allGroups();
        $result = [];

        foreach ($groupIds as $id) {
            if (!isset($catalog[$id])) {
                continue;
            }

            $node = $catalog[$id];

            foreach ($catalog as $candidate) {
                if ($candidate->lft <= $node->lft && $candidate->rgt >= $node->rgt) {
                    $result[] = $candidate->id;
                }
            }
        }

        return array_values(array_unique($result));
    }

    private static function expandDescendants(array $groupIds)
    {
        $catalog = self::allGroups();
        $result = [];

        foreach ($groupIds as $id) {
            if (!isset($catalog[$id])) {
                continue;
            }

            $node = $catalog[$id];

            foreach ($catalog as $candidate) {
                if ($candidate->lft >= $node->lft && $candidate->rgt <= $node->rgt) {
                    $result[] = $candidate->id;
                }
            }
        }

        return array_values(array_unique($result));
    }

    private static function requireUserId($user)
    {
        $userId = self::id($user);

        if ($userId <= 0 || !self::exists($userId)) {
            throw new InvalidArgumentException('Usuário inválido.');
        }

        return $userId;
    }

    private static function forgetUser($userId)
    {
        foreach (array_keys(self::$memo) as $key) {
            if (strpos($key, 'groups:' . (int) $userId . ':') === 0) {
                unset(self::$memo[$key]);
            }
        }
    }

    private static function codeIn($value, $codes)
    {
        if ($value === null) {
            return false;
        }

        foreach ((array) $codes as $code) {
            if (ltrim((string) $code, '0') === ltrim((string) $value, '0')) {
                return true;
            }
        }

        return false;
    }

    private static function intList(array $values)
    {
        return array_values(array_unique(array_filter(array_map('intval', $values), function ($value) {
            return $value > 0;
        })));
    }

    private static function normalizeText($text)
    {
        $text = trim((string) $text);

        $text = strtr($text, [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'Á' => 'a', 'À' => 'a', 'Â' => 'a', 'Ã' => 'a', 'Ä' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'É' => 'e', 'È' => 'e', 'Ê' => 'e', 'Ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'Í' => 'i', 'Ì' => 'i', 'Î' => 'i', 'Ï' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'Ó' => 'o', 'Ò' => 'o', 'Ô' => 'o', 'Õ' => 'o', 'Ö' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'Ú' => 'u', 'Ù' => 'u', 'Û' => 'u', 'Ü' => 'u',
            'ç' => 'c', 'Ç' => 'c', 'ñ' => 'n', 'Ñ' => 'n',
        ]);

        return mb_strtolower(preg_replace('/\s+/u', ' ', $text));
    }

    // 'MARIA DA SILVA' -> 'Maria da Silva'.
    private static function formatName($name)
    {
        $small = ['da', 'de', 'do', 'das', 'dos', 'e', 'di', 'du', 'del', 'van', 'von'];
        $words = preg_split('/\s+/u', mb_strtolower(trim((string) $name)));

        foreach ($words as $i => $word) {
            if ($word === '' || ($i > 0 && in_array($word, $small, true))) {
                continue;
            }

            $words[$i] = mb_strtoupper(mb_substr($word, 0, 1)) . mb_substr($word, 1);
        }

        return implode(' ', $words);
    }

    private static function nullableString($value)
    {
        return $value === null || trim((string) $value) === '' ? null : trim((string) $value);
    }

    private static function dateOrNull($value)
    {
        $value = trim((string) $value);

        return $value === '' || $value === self::NULL_DATE || strpos($value, '0000-00-00') === 0 ? null : $value;
    }

    private static function log($message, array $context = [], $level = 'warning')
    {
        try {
            if (class_exists('LogHelper') && method_exists('LogHelper', $level)) {
                LogHelper::$level($message, self::$logCategory, $context);
            }
        } catch (Throwable $error) {
        }
    }

    private static function audit($event, $userId, array $metadata)
    {
        try {
            if (self::hasHelper('AuditHelper') && method_exists('AuditHelper', 'log')) {
                AuditHelper::log($event, [
                    'category' => 'usuario',
                    'entity_type' => 'user',
                    'entity_id' => (int) $userId,
                    'metadata' => $metadata,
                ]);
            } else {
                self::log('Grupos alterados.', array_merge(['evento' => $event, 'user_id' => $userId], $metadata), 'info');
            }
        } catch (Throwable $error) {
        }
    }
}
