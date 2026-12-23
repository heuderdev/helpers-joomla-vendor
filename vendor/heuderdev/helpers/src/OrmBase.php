<?php

// Bloqueia só o acesso direto pela URL; carrega no Joomla, Laravel ou PHP puro.
if (!defined('_JEXEC') && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    die('Acesso restrito.');
}

if (!class_exists('DbConnectionHelper')) {
    require_once __DIR__ . '/DbConnectionHelper.php';
}

if (!class_exists('DbTransactionHelper')) {
    require_once __DIR__ . '/DbTransactionHelper.php';
}

if (!class_exists('DateHelper')) {
    require_once __DIR__ . '/DateHelper.php';
}

/**
 * Query builder fluente e base de models para tabelas do Joomla (MySQL e PostgreSQL).
 *
 * Use direto (new OrmBase('#__tabela')), via OrmTables::table() ou estenda para criar models
 * (protected $table, $softDeletes, $casts, $fillable...). where/orderBy/limit... devolvem
 * $this para encadear; get()/first()/paginate() executam e limpam a consulta.
 *
 * @see docs/orm-base-models.html
 * @see docs/orm-base-consultas.html
 * @see docs/orm-base-escrita.html
 */
class OrmBase
{
    /** @var object Driver de banco em uso (resolvido por DbConnectionHelper::resolve()). */
    protected $db;

    /**
     * @var string|object|null Conexão do model: null (conexão do Joomla), nome registrado no
     *                         DbConnectionHelper ou um driver. Pode ser trocada pela opção
     *                         'connection' no construtor/query().
     */
    protected $connection = null;

    /** @var string|null Cache do tipo de servidor (DbConnectionHelper::MYSQL ou ::POSTGRESQL). */
    protected $serverType = null;

    /** @var string Nome da tabela, com #__ para o prefixo do Joomla (aceita alias: '#__pedidos AS p'). */
    protected $table;

    /** @var string Coluna da chave primária (usada por find, update, delete, restore...). */
    protected $primaryKey = 'id';

    /** @var bool Preenche createdAtColumn/updatedAtColumn automaticamente ao gravar. */
    protected $timestamps = true;

    /** @var string Coluna preenchida na criação (e usada por latest()/oldest() por padrão). */
    protected $createdAtColumn = 'created_at';

    /** @var string Coluna preenchida a cada gravação. */
    protected $updatedAtColumn = 'updated_at';

    /** @var bool Se true, delete() só preenche deletedAtColumn e as consultas ignoram os excluídos. */
    protected $softDeletes = false;

    /** @var string Coluna usada no soft delete. */
    protected $deletedAtColumn = 'deleted_at';

    /** @var array<string, string> Conversões por coluna: int, float, bool, string, array/json, date/datetime. */
    protected $casts = [];

    /** @var string[] Colunas graváveis em create/update (vazio = todas as colunas da tabela). */
    protected $fillable = [];

    /** @var string[] Colunas que nunca são gravadas por create/update. */
    protected $guarded = [];

    /** @var string[]|null Cache das colunas da tabela (getTableColumns()). */
    protected $tableColumns = null;

    /** @var array<int, array<string, mixed>> Condições where acumuladas (estrutura interna). */
    protected $wheres = [];

    /** @var array<int, string> Colunas/expressões do SELECT acumuladas (vazio = *). */
    protected $selects = [];

    /** @var array<int, array{tabela: string, condicao: string|null, tipo: string}> JOINs acumulados. */
    protected $joins = [];

    /** @var string[] Cláusulas ORDER BY já escapadas. */
    protected $orders = [];

    /** @var string[] Colunas do GROUP BY já escapadas. */
    protected $groups = [];

    /** @var string[] Condições HAVING em SQL. */
    protected $havings = [];

    /** @var int|null LIMIT da consulta montada. */
    protected $limitValue = null;

    /** @var int|null OFFSET da consulta montada. */
    protected $offsetValue = null;

    /** @var bool Libera updateWhere()/deleteWhere() sem where na próxima operação. */
    protected $allowMassOperation = false;

    /** @var bool Com softDeletes, inclui os registros excluídos na próxima operação (withTrashed()). */
    protected $withTrashed = false;

    /** @var bool Se true, o SELECT termina em FOR UPDATE (exige transação ativa). */
    protected $lockForUpdate = false;

    /**
     * @var array<string, string> Opções aceitas no construtor e o tipo de cada uma ('string', 'bool', 'array').
     *                            Só as informadas sobrescrevem as propriedades; as demais mantêm o valor da
     *                            classe, o que permite models com protected $table e $softDeletes.
     */
    protected static $opcoesPermitidas = [
        'primaryKey' => 'string',
        'timestamps' => 'bool',
        'createdAtColumn' => 'string',
        'updatedAtColumn' => 'string',
        'softDeletes' => 'bool',
        'deletedAtColumn' => 'string',
        'casts' => 'array',
        'fillable' => 'array',
        'guarded' => 'array',
    ];

    /**
     * Cria a consulta/model para a tabela.
     *
     * Em um model que define protected $table, $table pode ser omitido.
     * Opções: 'connection', 'primaryKey', 'timestamps', 'createdAtColumn', 'updatedAtColumn',
     * 'softDeletes', 'deletedAtColumn', 'casts', 'fillable', 'guarded'.
     *
     * @param string|null $table Nome da tabela (#__ vira o prefixo do Joomla).
     * @param array{connection?: string|object|null, primaryKey?: string, timestamps?: bool, createdAtColumn?: string, updatedAtColumn?: string, softDeletes?: bool, deletedAtColumn?: string, casts?: array<string, string>, fillable?: string[], guarded?: string[]} $opcoes
     * @throws InvalidArgumentException Se nenhuma tabela for informada (parâmetro ou propriedade).
     */
    public function __construct($table = null, array $opcoes = [])
    {
        if ($table !== null) {
            $this->table = $table;
        }

        $this->table = trim((string) $this->table);

        if ($this->table === '') {
            throw new InvalidArgumentException(
                'A tabela deve ser informada ao instanciar ' .
                static::class .
                ' (parâmetro $table ou propriedade protected $table).'
            );
        }

        if (array_key_exists('connection', $opcoes)) {
            $this->connection = $opcoes['connection'];
        }

        $this->db = DbConnectionHelper::resolve($this->connection);

        foreach (static::$opcoesPermitidas as $opcao => $tipo) {
            if (!isset($opcoes[$opcao])) {
                continue;
            }

            $valor = $opcoes[$opcao];

            if ($tipo === 'bool') {
                $valor = (bool) $valor;
            } elseif ($tipo === 'array') {
                $valor = (array) $valor;
            }

            $this->$opcao = $valor;
        }
    }

    /**
     * Ponto de entrada dos models: PedidoModel::query()->where(...)->get().
     *
     * Cada chamada devolve uma instância nova, sem filtros de consultas anteriores.
     *
     * @param array<string, mixed> $opcoes Mesmas opções do construtor.
     * @return static
     *
     * @example PedidoModel::query()->where('status', 'pago')->get();
     */
    public static function query(array $opcoes = [])
    {
        return new static(null, $opcoes);
    }

    /**
     * Nova instância do model apontando para outra tabela.
     *
     * @param string $table Nome da tabela (#__ vira o prefixo do Joomla).
     * @param array<string, mixed> $opcoes Mesmas opções do construtor.
     * @return static
     */
    public static function tabela($table, array $opcoes = [])
    {
        return new static($table, $opcoes);
    }

    /**
     * Driver de banco usado por este model.
     *
     * @return object
     */
    public function db()
    {
        return $this->db;
    }

    /**
     * Tipo do servidor: DbConnectionHelper::MYSQL ou ::POSTGRESQL. Usado para gerar o SQL certo
     * onde os dois bancos diferem.
     *
     * @return string
     */
    public function serverType()
    {
        if ($this->serverType === null) {
            $this->serverType = DbConnectionHelper::serverType($this->db);
        }

        return $this->serverType;
    }

    /**
     * Diz se a conexão deste model é PostgreSQL.
     *
     * @return bool
     */
    protected function isPostgres()
    {
        return $this->serverType() === DbConnectionHelper::POSTGRESQL;
    }

    /**
     * Converte um valor do PHP para literal SQL: null vira NULL e bool vira 1/0.
     *
     * Sem isso, quote(false) e quote(null) geram '' (erro em colunas numéricas e booleanas no PostgreSQL).
     *
     * @param mixed $valor
     * @return string SQL já escapado.
     */
    protected function valorSql($valor)
    {
        if ($valor === null) {
            return 'NULL';
        }

        if (is_bool($valor)) {
            $valor = $valor ? 1 : 0;
        }

        return $this->db->quote($valor);
    }

    /**
     * Nome da tabela deste model, como foi informado (com #__).
     *
     * @return string
     */
    public function tabelaAtual()
    {
        return $this->table;
    }

    /**
     * Limpa where, select, join, order, group, having, limit/offset, allowMassOperation, withTrashed e lockForUpdate.
     *
     * @return static
     */
    public function newQuery()
    {
        $this->withTrashed = false;
        $this->wheres = [];
        $this->selects = [];
        $this->joins = [];
        $this->orders = [];
        $this->groups = [];
        $this->havings = [];
        $this->limitValue = null;
        $this->offsetValue = null;
        $this->allowMassOperation = false;
        $this->lockForUpdate = false;

        return $this;
    }

    /**
     * Libera updateWhere()/deleteWhere() sem nenhum where, atingindo a tabela inteira.
     * Vale só para a próxima operação.
     *
     * @return static
     */
    public function allowMassOperation()
    {
        $this->allowMassOperation = true;

        return $this;
    }

    /**
     * Com softDeletes, inclui os registros excluídos na próxima operação (leitura, find(), updateWhere(), deleteWhere()).
     *
     * Sem ele, consultas e escritas em massa só enxergam as linhas com deletedAtColumn NULL. Sem softDeletes, não muda nada.
     * Vale só para a próxima operação.
     *
     * @return static
     *
     * @example PedidoModel::query()->withTrashed()->where('cliente_id', 5)->updateWhere(['deleted_at' => null]);
     */
    public function withTrashed()
    {
        $this->withTrashed = true;

        return $this;
    }

    /**
     * Impede UPDATE/DELETE em massa sem where (a menos que allowMassOperation() tenha sido chamado).
     *
     * @param string $operacao Nome da operação, para a mensagem de erro.
     * @return void
     * @throws LogicException Se não houver where e a operação em massa não foi liberada.
     */
    protected function garantirFiltroParaOperacaoEmMassa($operacao)
    {
        if (!empty($this->wheres) || $this->allowMassOperation) {
            return;
        }

        $this->newQuery();

        throw new LogicException(
            'Operação ' . $operacao . ' sem where na tabela ' .
            $this->table . ' atingiria todos os registros. ' .
            'Chame allowMassOperation() se for intencional.'
        );
    }

    /**
     * Nomes das colunas da tabela (com cache).
     *
     * @return string[]
     * @throws RuntimeException Se o banco não conseguir listar as colunas.
     */
    protected function getTableColumns()
    {
        if ($this->tableColumns !== null) {
            return $this->tableColumns;
        }

        try {
            $colunas = $this->db->getTableColumns($this->table, false);

            $this->tableColumns = array_keys($colunas);
        } catch (Throwable $e) {
            throw new RuntimeException(
                'Não foi possível obter as colunas da tabela ' .
                $this->table . ': ' . $e->getMessage(),
                500,
                $e
            );
        }

        return $this->tableColumns;
    }

    /**
     * Mantém só as colunas que existem na tabela e passam por fillable/guarded.
     *
     * @param array<string, mixed> $dados [coluna => valor].
     * @return array<string, mixed>
     */
    protected function filtrarColunasValidas(array $dados)
    {
        $colunasValidas = $this->getTableColumns();

        $dadosFiltrados = [];

        foreach ($dados as $coluna => $valor) {
            if (!in_array($coluna, $colunasValidas, true)) {
                continue;
            }

            if (!empty($this->fillable)
                && !in_array($coluna, $this->fillable, true)) {
                continue;
            }

            if (!empty($this->guarded)
                && in_array($coluna, $this->guarded, true)) {
                continue;
            }

            $dadosFiltrados[$coluna] = $valor;
        }

        return $dadosFiltrados;
    }

    /**
     * Converte o valor lido do banco segundo $casts da coluna (null passa direto).
     *
     * Bool entende 't'/'f' do PostgreSQL; array/json decodifica texto JSON.
     *
     * @param string $coluna
     * @param mixed $valor
     * @return mixed
     */
    protected function aplicarCast($coluna, $valor)
    {
        if ($valor === null) {
            return null;
        }

        if (!isset($this->casts[$coluna])) {
            return $valor;
        }

        switch ($this->casts[$coluna]) {
            case 'int':
            case 'integer':
                return (int) $valor;

            case 'float':
            case 'double':
                return (float) $valor;

            case 'bool':
            case 'boolean':
                /*
                 * O driver nativo do PostgreSQL devolve 't'/'f', e
                 * (bool) 'f' seria true.
                 */
                if (is_string($valor)) {
                    $texto = strtolower(trim($valor));

                    if (in_array($texto, ['t', 'true'], true)) {
                        return true;
                    }

                    if (in_array($texto, ['f', 'false', ''], true)) {
                        return false;
                    }
                }

                return (bool) $valor;

            case 'string':
                return (string) $valor;

            case 'array':
            case 'json':
                return is_string($valor)
                    ? json_decode($valor, true)
                    : $valor;

            case 'datetime':
            case 'date':
                return (string) $valor;

            default:
                return $valor;
        }
    }

    /**
     * Aplica $casts nas propriedades do objeto lido.
     *
     * @param object|null $objeto
     * @return object|null
     */
    protected function aplicarCastsEmObjeto($objeto)
    {
        if ($objeto === null) {
            return null;
        }

        foreach ($this->casts as $coluna => $tipo) {
            if (property_exists($objeto, $coluna)) {
                $objeto->$coluna = $this->aplicarCast(
                    $coluna,
                    $objeto->$coluna
                );
            }
        }

        return $objeto;
    }

    /**
     * Aplica $casts em cada objeto da lista.
     *
     * @param array<int, object> $lista
     * @return array<int, object>
     */
    protected function aplicarCastsEmLista(array $lista)
    {
        foreach ($lista as $indice => $objeto) {
            $lista[$indice] = $this->aplicarCastsEmObjeto($objeto);
        }

        return $lista;
    }

    /**
     * Converte o valor para gravar: array vira JSON nas colunas array/json; bool vira 1/0.
     *
     * @param string $coluna
     * @param mixed $valor
     * @return mixed
     */
    protected function prepararValorParaPersistencia($coluna, $valor)
    {
        if (isset($this->casts[$coluna])
            && in_array($this->casts[$coluna], ['array', 'json'], true)) {
            return is_array($valor)
                ? json_encode(
                    $valor,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                )
                : $valor;
        }

        if (isset($this->casts[$coluna])
            && in_array($this->casts[$coluna], ['bool', 'boolean'], true)) {
            return $valor ? 1 : 0;
        }

        return $valor;
    }

    /**
     * Executa uma operação e padroniza o erro: qualquer exceção vira RuntimeException
     * "<mensagem> na tabela <tabela>: <erro original>", código 500, com a original em getPrevious().
     *
     * LogicException (uso incorreto do ORM, ex.: lockForUpdate() fora de transação) sobe sem embrulho.
     *
     * @param callable(): mixed $operacao
     * @param string $mensagemErro Início da mensagem de erro.
     * @return mixed O que $operacao devolver.
     * @throws LogicException
     * @throws RuntimeException
     */
    protected function executar(callable $operacao, $mensagemErro)
    {
        try {
            return $operacao();
        } catch (LogicException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new RuntimeException(
                $mensagemErro . ' na tabela ' .
                $this->table .
                ': ' . $e->getMessage(),
                500,
                $e
            );
        }
    }

    /**
     * Igual a executar(), mas limpa a consulta no final, com sucesso ou erro.
     * Usado pelos métodos que encerram uma consulta montada.
     *
     * @param callable(): mixed $operacao
     * @param string $mensagemErro Início da mensagem de erro.
     * @return mixed O que $operacao devolver.
     * @throws LogicException
     * @throws RuntimeException
     */
    protected function executarEResetar(callable $operacao, $mensagemErro)
    {
        try {
            return $this->executar($operacao, $mensagemErro);
        } finally {
            $this->newQuery();
        }
    }

    /**
     * Define as colunas do SELECT (acumula entre chamadas; sem nenhuma, usa *).
     *
     * Aceita um array ou várias colunas como argumentos: select('id', 'nome').
     *
     * @param string|string[] $colunas Coluna(s) ou expressão(ões) SQL.
     * @return static
     *
     * @example OrmTables::table('#__pedidos')->select(['id', 'total'])->get();
     */
    public function select($colunas)
    {
        $colunas = is_array($colunas)
            ? $colunas
            : func_get_args();

        foreach ($colunas as $coluna) {
            $this->selects[] = $coluna;
        }

        return $this;
    }

    /**
     * Aplica $callback só quando $valor é verdadeiro, sem quebrar a cadeia com if.
     *
     * Cuidado: '0', 0 e '' contam como falso. Se $valor for falso e $senao for callable, ele roda.
     *
     * @param mixed $valor Condição.
     * @param callable(static $q, mixed $valor): mixed $callback Recebe a consulta e o valor.
     * @param callable(static $q, mixed $valor): mixed|null $senao Roda quando $valor é falso.
     * @return static
     *
     * @example ->when($status, function ($q, $status) { $q->where('status', $status); })
     */
    public function when($valor, callable $callback, $senao = null)
    {
        if ($valor) {
            $callback($this, $valor);
        } elseif (is_callable($senao)) {
            $senao($this, $valor);
        }

        return $this;
    }

    /**
     * Acrescenta uma condição à lista de wheres.
     *
     * @param array<string, mixed> $condicao Estrutura com 'tipo' e dados da condição.
     * @param string $conector 'AND' ou 'OR'.
     * @return static
     */
    protected function adicionarWhere(array $condicao, $conector = 'AND')
    {
        $condicao['conector'] = $conector;

        $this->wheres[] = $condicao;

        return $this;
    }

    /**
     * Monta where de comparação a partir de func_get_args(): (coluna, valor) ou (coluna, operador, valor).
     *
     * Valor null vira IS NULL (operador =) ou IS NOT NULL (!= ou <>).
     *
     * @param array<int, mixed> $argumentos
     * @param string $conector 'AND' ou 'OR'.
     * @return static
     * @throws InvalidArgumentException Se o operador for inválido ou usado com null.
     */
    protected function adicionarWhereBasico(array $argumentos, $conector)
    {
        if (count($argumentos) === 2) {
            $operador = '=';
            $valor = $argumentos[1];
        } else {
            $operador = strtoupper(trim($argumentos[1]));
            $valor = $argumentos[2];
        }

        $operadoresPermitidos = [
            '=',
            '!=',
            '<>',
            '>',
            '<',
            '>=',
            '<=',
        ];

        if (!in_array($operador, $operadoresPermitidos, true)) {
            throw new InvalidArgumentException(
                'Operador de comparação inválido: ' . $operador
            );
        }

        /*
         * "coluna = NULL" nunca é verdadeiro em SQL. where('col', null)
         * vira IS NULL, e where('col', '!=', null) vira IS NOT NULL.
         */
        if ($valor === null) {
            if (!in_array($operador, ['=', '!=', '<>'], true)) {
                throw new InvalidArgumentException(
                    'O operador ' . $operador . ' não pode ser usado com null.'
                );
            }

            return $this->adicionarWhere([
                'tipo' => 'nulo',
                'coluna' => $argumentos[0],
                'negado' => $operador !== '=',
            ], $conector);
        }

        return $this->adicionarWhere([
            'tipo' => 'basico',
            'coluna' => $argumentos[0],
            'operador' => $operador,
            'valor' => $valor,
        ], $conector);
    }

    /**
     * Condição AND: where('col', valor) ou where('col', operador, valor).
     *
     * Operadores: =, !=, <>, >, <, >=, <=. Valor null vira IS NULL (ou IS NOT NULL com != / <>).
     * O valor é sempre escapado.
     *
     * @param string $coluna
     * @param mixed $operadorOuValor Operador (com 3 argumentos) ou o valor (com 2).
     * @param mixed $valor Valor, quando o segundo argumento é o operador.
     * @return static
     * @throws InvalidArgumentException Se o operador for inválido.
     *
     * @example ->where('status', 'pago')->where('total', '>', 100)
     */
    public function where($coluna, $operadorOuValor, $valor = null)
    {
        return $this->adicionarWhereBasico(func_get_args(), 'AND');
    }

    /**
     * Condição OR: mesmos argumentos de where().
     *
     * @param string $coluna
     * @param mixed $operadorOuValor Operador (com 3 argumentos) ou o valor (com 2).
     * @param mixed $valor Valor, quando o segundo argumento é o operador.
     * @return static
     * @throws InvalidArgumentException Se o operador for inválido.
     */
    public function orWhere($coluna, $operadorOuValor, $valor = null)
    {
        return $this->adicionarWhereBasico(func_get_args(), 'OR');
    }

    /**
     * Condição AND coluna IN (...). Lista vazia gera condição sempre falsa (1 = 0).
     *
     * @param string $coluna
     * @param array<int, mixed> $valores
     * @return static
     */
    public function whereIn($coluna, array $valores)
    {
        return $this->adicionarWhere([
            'tipo' => 'in',
            'coluna' => $coluna,
            'valores' => $valores,
            'negado' => false,
        ]);
    }

    /**
     * Condição OR coluna IN (...). Lista vazia gera condição sempre falsa (1 = 0).
     *
     * @param string $coluna
     * @param array<int, mixed> $valores
     * @return static
     */
    public function orWhereIn($coluna, array $valores)
    {
        return $this->adicionarWhere([
            'tipo' => 'in',
            'coluna' => $coluna,
            'valores' => $valores,
            'negado' => false,
        ], 'OR');
    }

    /**
     * Condição AND coluna NOT IN (...). Lista vazia gera condição sempre verdadeira (1 = 1).
     *
     * @param string $coluna
     * @param array<int, mixed> $valores
     * @return static
     */
    public function whereNotIn($coluna, array $valores)
    {
        return $this->adicionarWhere([
            'tipo' => 'in',
            'coluna' => $coluna,
            'valores' => $valores,
            'negado' => true,
        ]);
    }

    /**
     * Condição AND coluna IS NULL.
     *
     * @param string $coluna
     * @return static
     */
    public function whereNull($coluna)
    {
        return $this->adicionarWhere([
            'tipo' => 'nulo',
            'coluna' => $coluna,
            'negado' => false,
        ]);
    }

    /**
     * Condição OR coluna IS NULL.
     *
     * @param string $coluna
     * @return static
     */
    public function orWhereNull($coluna)
    {
        return $this->adicionarWhere([
            'tipo' => 'nulo',
            'coluna' => $coluna,
            'negado' => false,
        ], 'OR');
    }

    /**
     * Condição AND coluna IS NOT NULL.
     *
     * @param string $coluna
     * @return static
     */
    public function whereNotNull($coluna)
    {
        return $this->adicionarWhere([
            'tipo' => 'nulo',
            'coluna' => $coluna,
            'negado' => true,
        ]);
    }

    /**
     * Condição AND coluna BETWEEN inicial AND final.
     *
     * @param string $coluna
     * @param mixed $valorInicial
     * @param mixed $valorFinal
     * @return static
     */
    public function whereBetween($coluna, $valorInicial, $valorFinal)
    {
        return $this->adicionarWhere([
            'tipo' => 'entre',
            'coluna' => $coluna,
            'valorInicial' => $valorInicial,
            'valorFinal' => $valorFinal,
        ]);
    }

    /**
     * Condição AND coluna LIKE '%valor%' (ILIKE no PostgreSQL, para ignorar maiúsculas como no MySQL).
     *
     * O valor é escapado e envolvido em %...% automaticamente.
     *
     * @param string $coluna
     * @param string $valor Texto a procurar.
     * @return static
     */
    public function whereLike($coluna, $valor)
    {
        return $this->adicionarWhere([
            'tipo' => 'like',
            'coluna' => $coluna,
            'valor' => $valor,
        ]);
    }

    /**
     * Condição OR coluna LIKE '%valor%' (ILIKE no PostgreSQL).
     *
     * @param string $coluna
     * @param string $valor Texto a procurar.
     * @return static
     */
    public function orWhereLike($coluna, $valor)
    {
        return $this->adicionarWhere([
            'tipo' => 'like',
            'coluna' => $coluna,
            'valor' => $valor,
        ], 'OR');
    }

    /**
     * Condição AND com SQL escrito à mão. Não é escapado: nunca concatene dados do usuário aqui.
     *
     * @param string $expressaoSql Expressão SQL.
     * @return static
     */
    public function whereRaw($expressaoSql)
    {
        return $this->adicionarWhere([
            'tipo' => 'raw',
            'expressao' => $expressaoSql,
        ]);
    }

    /**
     * Agrupa condições entre parênteses: ativo = 1 AND (estoque <= 5 OR preco <= 0).
     *
     * Dentro do callback use só métodos where*. Grupo vazio é ignorado.
     *
     * @param callable(static $q): mixed $callback Monta as condições do grupo.
     * @param string $conector 'AND' ou 'OR' (como o grupo se liga ao resto).
     * @return static
     *
     * @example ->where('ativo', 1)->whereGroup(function ($q) { $q->where('estoque', '<=', 5)->orWhere('preco', '<=', 0); })
     */
    public function whereGroup(callable $callback, $conector = 'AND')
    {
        $wheresExternos = $this->wheres;
        $this->wheres = [];

        try {
            $callback($this);

            $wheresDoGrupo = $this->wheres;
        } finally {
            $this->wheres = $wheresExternos;
        }

        if (empty($wheresDoGrupo)) {
            return $this;
        }

        return $this->adicionarWhere([
            'tipo' => 'grupo',
            'wheres' => $wheresDoGrupo,
        ], $conector);
    }

    /**
     * Como whereGroup(), ligando o grupo com OR.
     *
     * @param callable(static $q): mixed $callback Monta as condições do grupo.
     * @return static
     */
    public function orWhereGroup(callable $callback)
    {
        return $this->whereGroup($callback, 'OR');
    }

    /**
     * Adiciona um JOIN. A condição ON vai como SQL (não escapada).
     *
     * Tipos: INNER, LEFT, LEFT OUTER, RIGHT, RIGHT OUTER, CROSS (aceita também "LEFT JOIN" etc.).
     * FULL JOIN lança exceção (sem suporte no MySQL).
     *
     * @param string $tabela Tabela, com alias opcional ('#__itens i').
     * @param string|null $condicao Condição ON; obrigatória, exceto em CROSS.
     * @param string $tipo Tipo do JOIN.
     * @return static
     * @throws InvalidArgumentException Se tabela/condição faltar ou o tipo for inválido.
     * @throws RuntimeException Para FULL OUTER JOIN.
     */
    public function join($tabela, $condicao = null, $tipo = 'INNER')
    {
        $tabela = trim((string) $tabela);
        $tipo = strtoupper(trim((string) $tipo));

        if ($tabela === '') {
            throw new InvalidArgumentException(
                'A tabela do JOIN deve ser informada.'
            );
        }

        $tiposNormalizados = [
            'INNER JOIN' => 'INNER',
            'LEFT JOIN' => 'LEFT',
            'LEFT OUTER JOIN' => 'LEFT OUTER',
            'RIGHT JOIN' => 'RIGHT',
            'RIGHT OUTER JOIN' => 'RIGHT OUTER',
            'CROSS JOIN' => 'CROSS',
        ];

        if (isset($tiposNormalizados[$tipo])) {
            $tipo = $tiposNormalizados[$tipo];
        }

        $tiposPermitidos = [
            'INNER',
            'LEFT',
            'LEFT OUTER',
            'RIGHT',
            'RIGHT OUTER',
            'CROSS',
        ];

        if ($tipo === 'FULL'
            || $tipo === 'FULL OUTER'
            || $tipo === 'FULL JOIN'
            || $tipo === 'FULL OUTER JOIN') {
            throw new RuntimeException(
                'FULL OUTER JOIN não é suportado nativamente pelo MySQL/MariaDB. ' .
                'Utilize UNION entre LEFT JOIN e RIGHT JOIN ou uma consulta SQL específica.'
            );
        }

        if (!in_array($tipo, $tiposPermitidos, true)) {
            throw new InvalidArgumentException(
                'Tipo de JOIN inválido: ' . $tipo
            );
        }

        if ($tipo !== 'CROSS' && trim((string) $condicao) === '') {
            throw new InvalidArgumentException(
                'A condição ON é obrigatória para JOIN do tipo ' . $tipo . '.'
            );
        }

        $this->joins[] = [
            'tabela' => $tabela,
            'condicao' => $condicao,
            'tipo' => $tipo,
        ];

        return $this;
    }

    /**
     * INNER JOIN.
     *
     * @param string $tabela Tabela, com alias opcional.
     * @param string $condicao Condição ON em SQL.
     * @return static
     */
    public function innerJoin($tabela, $condicao)
    {
        return $this->join($tabela, $condicao, 'INNER');
    }

    /**
     * LEFT JOIN.
     *
     * @param string $tabela Tabela, com alias opcional.
     * @param string $condicao Condição ON em SQL.
     * @return static
     */
    public function leftJoin($tabela, $condicao)
    {
        return $this->join($tabela, $condicao, 'LEFT');
    }

    /**
     * LEFT OUTER JOIN.
     *
     * @param string $tabela Tabela, com alias opcional.
     * @param string $condicao Condição ON em SQL.
     * @return static
     */
    public function leftOuterJoin($tabela, $condicao)
    {
        return $this->join($tabela, $condicao, 'LEFT OUTER');
    }

    /**
     * RIGHT JOIN.
     *
     * @param string $tabela Tabela, com alias opcional.
     * @param string $condicao Condição ON em SQL.
     * @return static
     */
    public function rightJoin($tabela, $condicao)
    {
        return $this->join($tabela, $condicao, 'RIGHT');
    }

    /**
     * RIGHT OUTER JOIN.
     *
     * @param string $tabela Tabela, com alias opcional.
     * @param string $condicao Condição ON em SQL.
     * @return static
     */
    public function rightOuterJoin($tabela, $condicao)
    {
        return $this->join($tabela, $condicao, 'RIGHT OUTER');
    }

    /**
     * CROSS JOIN (sem condição ON).
     *
     * @param string $tabela Tabela, com alias opcional.
     * @return static
     */
    public function crossJoin($tabela)
    {
        return $this->join($tabela, null, 'CROSS');
    }

    /**
     * Acrescenta ORDER BY (a coluna é escapada).
     *
     * @param string $coluna
     * @param string $direcao 'ASC' ou 'DESC'; qualquer outro valor vira 'ASC'.
     * @return static
     */
    public function orderBy($coluna, $direcao = 'ASC')
    {
        $direcao = strtoupper($direcao) === 'DESC'
            ? 'DESC'
            : 'ASC';

        $this->orders[] = $this->db->quoteName($coluna) . ' ' . $direcao;

        return $this;
    }

    /**
     * ORDER BY coluna DESC (mais recentes primeiro).
     *
     * @param string|null $coluna Padrão: createdAtColumn.
     * @return static
     */
    public function latest($coluna = null)
    {
        return $this->orderBy(
            $coluna !== null ? $coluna : $this->createdAtColumn,
            'DESC'
        );
    }

    /**
     * ORDER BY coluna ASC (mais antigos primeiro).
     *
     * @param string|null $coluna Padrão: createdAtColumn.
     * @return static
     */
    public function oldest($coluna = null)
    {
        return $this->orderBy(
            $coluna !== null ? $coluna : $this->createdAtColumn,
            'ASC'
        );
    }

    /**
     * Acrescenta GROUP BY (a coluna é escapada).
     *
     * @param string $coluna
     * @return static
     */
    public function groupBy($coluna)
    {
        $this->groups[] = $this->db->quoteName($coluna);

        return $this;
    }

    /**
     * Acrescenta HAVING com SQL escrito à mão. Não é escapado: nunca concatene dados do usuário aqui.
     *
     * @param string $condicaoSql
     * @return static
     */
    public function having($condicaoSql)
    {
        $this->havings[] = $condicaoSql;

        return $this;
    }

    /**
     * Define LIMIT e OFFSET.
     *
     * @param int $quantidade Máximo de linhas.
     * @param int $offset Linhas a pular.
     * @return static
     */
    public function limit($quantidade, $offset = 0)
    {
        $this->limitValue = (int) $quantidade;
        $this->offsetValue = (int) $offset;

        return $this;
    }

    /**
     * SELECT ... FOR UPDATE: trava as linhas lidas até o fim da transação.
     *
     * Use para "ler, conferir e depois gravar". Fora de transação lança LogicException ao executar;
     * não pode ser combinado com count/sum/avg/min/max.
     *
     * @return static
     *
     * @example DbTransactionHelper::run(function () use ($id) { $p = ProdutoModel::query()->where('id', $id)->lockForUpdate()->first(); });
     */
    public function lockForUpdate()
    {
        $this->lockForUpdate = true;

        return $this;
    }

    /**
     * Aplica os wheres acumulados ao query do Joomla, entre parênteses.
     *
     * @param object $query Query do Joomla.
     * @return object O mesmo query.
     */
    protected function montarWheres($query)
    {
        if (empty($this->wheres)) {
            return $query;
        }

        /*
         * Parênteses isolam os OR do usuário dos filtros adicionados depois
         * (ex.: soft delete), já que o Joomla junta os where com AND.
         */
        $query->where('(' . $this->montarExpressaoWheres($this->wheres) . ')');

        return $query;
    }

    /**
     * Junta as condições em uma expressão SQL (AND/OR na ordem em que foram adicionadas).
     *
     * @param array<int, array<string, mixed>> $wheres
     * @return string
     */
    protected function montarExpressaoWheres(array $wheres)
    {
        $expressoes = [];

        foreach (array_values($wheres) as $indice => $condicao) {
            $sql = $this->montarCondicaoUnica($condicao);

            $expressoes[] = $indice === 0
                ? $sql
                : $condicao['conector'] . ' ' . $sql;
        }

        return implode(' ', $expressoes);
    }

    /**
     * Converte uma condição where em SQL.
     *
     * @param array<string, mixed> $condicao
     * @return string
     * @throws RuntimeException Se o tipo de condição for desconhecido.
     */
    protected function montarCondicaoUnica(array $condicao)
    {
        switch ($condicao['tipo']) {
            case 'basico':
                return $this->db->quoteName($condicao['coluna']) .
                    ' ' . $condicao['operador'] .
                    ' ' . $this->valorSql($condicao['valor']);

            case 'in':
                if (empty($condicao['valores'])) {
                    return $condicao['negado'] ? '1 = 1' : '1 = 0';
                }

                $valoresEscapados = array_map(
                    [$this, 'valorSql'],
                    $condicao['valores']
                );

                return $this->db->quoteName($condicao['coluna']) .
                    ($condicao['negado'] ? ' NOT IN (' : ' IN (') .
                    implode(',', $valoresEscapados) .
                    ')';

            case 'nulo':
                return $this->db->quoteName($condicao['coluna']) .
                    ($condicao['negado'] ? ' IS NOT NULL' : ' IS NULL');

            case 'entre':
                return $this->db->quoteName($condicao['coluna']) .
                    ' BETWEEN ' .
                    $this->valorSql($condicao['valorInicial']) .
                    ' AND ' .
                    $this->valorSql($condicao['valorFinal']);

            case 'like':
                $valorEscapado = $this->db->escape(
                    $condicao['valor'],
                    true
                );

                /*
                 * No PostgreSQL o LIKE diferencia maiúsculas; no MySQL, com
                 * as collations usuais, não. ILIKE dá o mesmo resultado.
                 */
                return $this->db->quoteName($condicao['coluna']) .
                    ($this->isPostgres() ? ' ILIKE ' : ' LIKE ') .
                    $this->db->quote('%' . $valorEscapado . '%', false);

            case 'raw':
                return $condicao['expressao'];

            case 'grupo':
                return '(' . $this->montarExpressaoWheres($condicao['wheres']) . ')';

            default:
                throw new RuntimeException(
                    'Tipo de condição where desconhecido: ' .
                    $condicao['tipo']
                );
        }
    }

    /**
     * Escapa a tabela e o alias opcional: '#__pedidos', '#__pedidos AS p' ou '#__pedidos p'
     * viram `#__pedidos` ou `#__pedidos` AS `p`.
     *
     * @param string $tabela
     * @return string
     */
    protected function montarTabelaComAlias($tabela)
    {
        $tabela = trim((string) $tabela);

        if (preg_match(
            '/^(.+?)\s+AS\s+([a-zA-Z_][a-zA-Z0-9_]*)$/i',
            $tabela,
            $matches
        )) {
            return $this->db->quoteName(
                trim($matches[1]),
                trim($matches[2])
            );
        }

        if (preg_match(
            '/^([^\s]+)\s+([a-zA-Z_][a-zA-Z0-9_]*)$/',
            $tabela,
            $matches
        )) {
            return $this->db->quoteName(
                trim($matches[1]),
                trim($matches[2])
            );
        }

        return $this->db->quoteName($tabela);
    }

    /**
     * Aplica os JOINs acumulados ao query do Joomla.
     *
     * @param object $query Query do Joomla.
     * @return object O mesmo query.
     */
    protected function montarJoins($query)
    {
        foreach ($this->joins as $join) {
            $tipo = $join['tipo'];
            $tabela = $join['tabela'];
            $condicao = $join['condicao'];

            if ($tipo === 'CROSS') {
                $query->join('CROSS', $tabela);
                continue;
            }

            $query->join(
                $tipo,
                $tabela . ' ON ' . $condicao
            );
        }

        return $query;
    }

    /**
     * Monta o SELECT completo (select, from, joins, wheres, soft delete, group, having, order).
     *
     * @return object Query do Joomla.
     */
    protected function montarQueryBase()
    {
        $query = $this->db->getQuery(true);

        $colunasSelecionadas = !empty($this->selects)
            ? $this->selects
            : ['*'];

        $query->select($colunasSelecionadas);
        $query->from($this->montarTabelaComAlias($this->table));

        $this->montarJoins($query);
        $this->montarWheres($query);

        if ($this->softDeletes && !$this->withTrashed) {
            $query->where(
                $this->db->quoteName($this->deletedAtColumn) .
                ' IS NULL'
            );
        }

        foreach ($this->groups as $grupo) {
            $query->group($grupo);
        }

        foreach ($this->havings as $having) {
            $query->having($having);
        }

        foreach ($this->orders as $order) {
            $query->order($order);
        }

        return $query;
    }

    /**
     * Entrega o SELECT ao driver. Com lockForUpdate(), monta o LIMIT/OFFSET no SQL e acrescenta FOR UPDATE.
     *
     * @param object|string $query Query do Joomla ou SQL pronto.
     * @param int $offset
     * @param int $limite 0 = sem limite.
     * @return void
     * @throws LogicException Se lockForUpdate() for usado fora de transação.
     */
    protected function prepararSelect($query, $offset = 0, $limite = 0)
    {
        $offset = (int) $offset;
        $limite = (int) $limite;

        if (!$this->lockForUpdate) {
            $this->db->setQuery($query, $offset, $limite);

            return;
        }

        if (!DbTransactionHelper::isActive($this->db)) {
            throw new LogicException(
                'lockForUpdate() só tem efeito dentro de uma transação. ' .
                'Use DbTransactionHelper::run() ou $orm->transaction().'
            );
        }

        $sql = (string) $query;

        if ($limite > 0) {
            $sql .= ' LIMIT ' . $limite . ' OFFSET ' . $offset;
        }

        $this->db->setQuery($sql . ' FOR UPDATE');
    }

    /**
     * Recusa lockForUpdate() com COUNT/SUM/AVG/MIN/MAX (o PostgreSQL não aceita; vale nos dois bancos).
     *
     * @param string $funcao Nome da agregação, para a mensagem.
     * @return void
     * @throws LogicException Se lockForUpdate() estiver ativo.
     */
    protected function recusarLockEmAgregacao($funcao)
    {
        if (!$this->lockForUpdate) {
            return;
        }

        $this->newQuery();

        throw new LogicException(
            'lockForUpdate() não pode ser usado com ' . $funcao . '(). ' .
            'Trave as linhas com get()/first() e calcule a partir delas.'
        );
    }

    /**
     * Executa a consulta e devolve todas as linhas (com $casts aplicados). Limpa a consulta no fim.
     *
     * @return array<int, object> Linhas como objetos (lista vazia se nada for encontrado).
     * @throws RuntimeException Em erro do banco.
     * @throws LogicException Se lockForUpdate() for usado fora de transação.
     *
     * @example OrmTables::table('#__pedidos')->where('status', 'pago')->orderBy('id', 'DESC')->limit(10)->get();
     */
    public function get()
    {
        return $this->executarEResetar(function () {
            $this->prepararSelect(
                $this->montarQueryBase(),
                $this->offsetValue,
                $this->limitValue
            );

            return $this->aplicarCastsEmLista(
                $this->db->loadObjectList()
            );
        }, 'Erro ao executar consulta');
    }

    /**
     * Primeira linha da consulta (aplica LIMIT 1) ou null.
     *
     * @return object|null
     * @throws RuntimeException Em erro do banco.
     */
    public function first()
    {
        $this->limitValue = 1;
        $this->offsetValue = 0;

        $resultado = $this->get();

        return !empty($resultado)
            ? $resultado[0]
            : null;
    }

    /**
     * Todas as linhas da tabela, descartando filtros já montados.
     *
     * @return array<int, object>
     * @throws RuntimeException Em erro do banco.
     */
    public function all()
    {
        return $this->newQuery()->get();
    }

    /**
     * Busca pela chave primária (descarta filtros já montados; mantém withTrashed()).
     *
     * @param int|string $id Convertido para int.
     * @return object|null
     */
    public function find($id)
    {
        $comExcluidos = $this->withTrashed;

        $this->newQuery();
        $this->withTrashed = $comExcluidos;

        $this->where($this->primaryKey, (int) $id);

        return $this->first();
    }

    /**
     * Como find(), mas lança se não encontrar.
     *
     * @param int|string $id Convertido para int.
     * @return object
     * @throws RuntimeException Código 404 se o registro não existir.
     */
    public function findOrFail($id)
    {
        $registro = $this->find($id);

        if ($registro === null) {
            throw new RuntimeException(
                'Registro não encontrado na tabela ' .
                $this->table .
                ' para o ID ' . (int) $id . '.',
                404
            );
        }

        return $registro;
    }

    /**
     * Primeira linha em que a coluna é igual ao valor (descarta filtros já montados).
     *
     * @param string $coluna
     * @param mixed $valor
     * @return object|null
     */
    public function findBy($coluna, $valor)
    {
        $this->newQuery();

        $this->where($coluna, $valor);

        return $this->first();
    }

    /**
     * Valor de uma coluna da primeira linha, ou null.
     *
     * @param string $coluna
     * @return mixed Valor do banco (normalmente string) ou null.
     * @throws RuntimeException Em erro do banco.
     */
    public function value($coluna)
    {
        $this->select([$coluna]);

        return $this->executarEResetar(function () {
            $this->prepararSelect($this->montarQueryBase(), 0, 1);

            return $this->db->loadResult();
        }, 'Erro ao obter valor da coluna ' . $coluna);
    }

    /**
     * Lista os valores de uma coluna. Com $colunaChave devolve [chave => valor].
     *
     * @param string $coluna
     * @param string|null $colunaChave Coluna usada como chave do array.
     * @return array<int|string, mixed>
     * @throws RuntimeException Em erro do banco.
     *
     * @example OrmTables::table('#__categorias')->pluck('titulo', 'id');
     */
    public function pluck($coluna, $colunaChave = null)
    {
        $colunas = $colunaChave !== null
            ? [$coluna, $colunaChave]
            : [$coluna];

        $this->select($colunas);

        return $this->executarEResetar(function () use ($coluna, $colunaChave) {
            $this->prepararSelect(
                $this->montarQueryBase(),
                $this->offsetValue,
                $this->limitValue
            );

            return $colunaChave !== null
                ? $this->db->loadAssocList($colunaChave, $coluna)
                : $this->db->loadColumn();
        }, 'Erro ao executar pluck');
    }

    /**
     * Diz se a consulta devolve ao menos uma linha.
     *
     * @return bool
     * @throws RuntimeException Em erro do banco.
     */
    public function exists()
    {
        $this->select(['1']);

        return $this->executarEResetar(function () {
            $this->prepararSelect($this->montarQueryBase(), 0, 1);

            return $this->db->loadResult() !== null;
        }, 'Erro ao verificar existência');
    }

    /**
     * Conta as linhas da consulta (COUNT).
     *
     * Com groupBy() ou having(), conta as linhas do resultado agrupado (os grupos), e $coluna é ignorada.
     *
     * @param string $coluna '*' ou uma coluna (não conta NULLs).
     * @return int
     * @throws RuntimeException Em erro do banco.
     * @throws LogicException Se lockForUpdate() estiver ativo.
     */
    public function count($coluna = '*')
    {
        $this->recusarLockEmAgregacao('count');

        if (!empty($this->groups) || !empty($this->havings)) {
            return $this->contarAgrupado();
        }

        $this->selects = [
            'COUNT(' .
            ($coluna === '*'
                ? '*'
                : $this->db->quoteName($coluna)) .
            ') AS total',
        ];

        return $this->executarEResetar(function () {
            $this->prepararSelect($this->montarQueryBase());

            return (int) $this->db->loadResult();
        }, 'Erro ao contar registros');
    }

    /**
     * Conta as linhas de uma consulta com GROUP BY/HAVING: SELECT COUNT(*) FROM (consulta) AS contagem.
     *
     * Sem select(), a subconsulta seleciona só as colunas do GROUP BY (ou 1, se houver só HAVING).
     *
     * @return int
     * @throws RuntimeException Em erro do banco.
     */
    protected function contarAgrupado()
    {
        if (empty($this->selects)) {
            $this->selects = !empty($this->groups) ? $this->groups : ['1'];
        }

        // A ordem não muda a contagem e só pesa na subconsulta.
        $this->orders = [];

        return $this->executarEResetar(function () {
            $subconsulta = (string) $this->montarQueryBase();

            $this->prepararSelect(
                'SELECT COUNT(*) AS total FROM (' . $subconsulta . ') ' . $this->db->quoteName('contagem')
            );

            return (int) $this->db->loadResult();
        }, 'Erro ao contar registros');
    }

    /**
     * Soma uma coluna.
     *
     * @param string $coluna
     * @return float|null null se não houver linhas.
     */
    public function sum($coluna)
    {
        return $this->agregar('SUM', $coluna);
    }

    /**
     * Média de uma coluna.
     *
     * @param string $coluna
     * @return float|null null se não houver linhas.
     */
    public function avg($coluna)
    {
        return $this->agregar('AVG', $coluna);
    }

    /**
     * Menor valor de uma coluna.
     *
     * @param string $coluna
     * @return float|null null se não houver linhas.
     */
    public function min($coluna)
    {
        return $this->agregar('MIN', $coluna);
    }

    /**
     * Maior valor de uma coluna.
     *
     * @param string $coluna
     * @return float|null null se não houver linhas.
     */
    public function max($coluna)
    {
        return $this->agregar('MAX', $coluna);
    }

    /**
     * Executa uma função de agregação sobre a coluna.
     *
     * @param string $funcao SUM, AVG, MIN ou MAX.
     * @param string $coluna
     * @return float|null
     * @throws LogicException Se lockForUpdate() estiver ativo.
     */
    protected function agregar($funcao, $coluna)
    {
        $this->recusarLockEmAgregacao(strtolower($funcao));

        $this->selects = [
            $funcao .
            '(' .
            $this->db->quoteName($coluna) .
            ') AS agregado',
        ];

        return $this->executarEResetar(function () {
            $this->prepararSelect($this->montarQueryBase());

            $resultado = $this->db->loadResult();

            return $resultado !== null
                ? (float) $resultado
                : null;
        }, 'Erro ao calcular ' . $funcao);
    }

    /**
     * Pagina a consulta: conta o total e busca só a página pedida.
     *
     * @param int $porPagina Itens por página (mínimo 1).
     * @param int $paginaAtual Página, a partir de 1.
     * @return array{itens: array<int, object>, total: int, por_pagina: int, pagina_atual: int, total_paginas: int, paginacao: JPagination}
     * @throws RuntimeException Em erro do banco.
     *
     * @example OrmTables::table('#__pedidos')->orderBy('id', 'DESC')->paginate(20, 2);
     */
    public function paginate($porPagina = 15, $paginaAtual = 1)
    {
        $porPagina = max(1, (int) $porPagina);
        $paginaAtual = max(1, (int) $paginaAtual);

        $clone = clone $this;

        try {
            $totalGeral = $clone->count();
        } catch (Throwable $e) {
            $this->newQuery();

            throw $e;
        }

        $offset = ($paginaAtual - 1) * $porPagina;

        $this->limit($porPagina, $offset);

        $itens = $this->get();

        $paginacao = new JPagination(
            $totalGeral,
            $offset,
            $porPagina
        );

        return [
            'itens' => $itens,
            'total' => $totalGeral,
            'por_pagina' => $porPagina,
            'pagina_atual' => $paginaAtual,
            'total_paginas' => (int) ceil(
                $totalGeral / max(1, $porPagina)
            ),
            'paginacao' => $paginacao,
        ];
    }

    /**
     * Processa a consulta em lotes, sem carregar tudo na memória.
     *
     * Retornar false no callback interrompe. Sem orderBy, ordena pela chave primária. A paginação é por
     * OFFSET: se o callback alterar uma coluna usada no where, registros serão pulados (filtre por id > último).
     *
     * @param int $tamanho Linhas por lote (mínimo 1).
     * @param callable(array<int, object> $lote, int $numeroDoLote): mixed $callback Recebe o lote e o número dele (a partir de 1).
     * @return int Quantidade de lotes processados.
     *
     * @example PedidoModel::query()->where('status', 'pago')->chunk(500, function ($lote, $n) { foreach ($lote as $p) { echo $p->id; } });
     */
    public function chunk($tamanho, callable $callback)
    {
        $tamanho = max(1, (int) $tamanho);

        $base = clone $this;
        $this->newQuery();

        if (empty($base->orders)) {
            $base->orderBy($this->primaryKey);
        }

        $numeroDoLote = 0;

        do {
            $consulta = clone $base;

            $lote = $consulta
                ->limit($tamanho, $numeroDoLote * $tamanho)
                ->get();

            if (empty($lote)) {
                break;
            }

            $numeroDoLote++;

            if ($callback($lote, $numeroDoLote) === false) {
                break;
            }
        } while (count($lote) === $tamanho);

        return $numeroDoLote;
    }

    /**
     * Filtra colunas, preenche timestamps (UTC) e converte os valores (json, bool) para gravar.
     *
     * @param array<string, mixed> $dados
     * @param bool $criando true preenche também createdAtColumn.
     * @return array<string, mixed> [coluna => valor pronto para o banco].
     */
    protected function prepararDadosParaGravar(array $dados, $criando)
    {
        $dados = $this->filtrarColunasValidas($dados);

        if ($this->timestamps) {
            // UTC, como o restante do Joomla (date() usaria o fuso do servidor).
            $agora = DateHelper::nowSql();

            if ($criando) {
                $dados[$this->createdAtColumn] = $agora;
            }

            $dados[$this->updatedAtColumn] = $agora;
        }

        foreach ($dados as $coluna => $valor) {
            $dados[$coluna] = $this->prepararValorParaPersistencia(
                $coluna,
                $valor
            );
        }

        return $dados;
    }

    /**
     * Acrescenta SET coluna = valor ao UPDATE.
     *
     * @param object $query Query de UPDATE do Joomla.
     * @param array<string, mixed> $dados
     * @return object O mesmo query.
     */
    protected function aplicarSet($query, array $dados)
    {
        foreach ($dados as $coluna => $valor) {
            $query->set(
                $this->db->quoteName($coluna) .
                ' = ' .
                $this->valorSql($valor)
            );
        }

        return $query;
    }

    /**
     * Filtra o query pela chave primária.
     *
     * @param object $query Query do Joomla.
     * @param int|string $id Convertido para int.
     * @return object O mesmo query.
     */
    protected function whereChavePrimaria($query, $id)
    {
        return $query->where(
            $this->db->quoteName($this->primaryKey) .
            ' = ' .
            (int) $id
        );
    }

    /**
     * Query UPDATE da tabela.
     *
     * @return object Query do Joomla.
     */
    protected function novaQueryUpdate()
    {
        return $this->db
            ->getQuery(true)
            ->update($this->db->quoteName($this->table));
    }

    /**
     * Query DELETE da tabela.
     *
     * @return object Query do Joomla.
     */
    protected function novaQueryDelete()
    {
        return $this->db
            ->getQuery(true)
            ->delete($this->db->quoteName($this->table));
    }

    /**
     * Executa um UPDATE/DELETE/INSERT já montado.
     *
     * @param object $query Query do Joomla.
     * @return int Linhas afetadas.
     */
    protected function executarEscrita($query)
    {
        $this->db->setQuery($query);
        $this->db->execute();

        return (int) $this->db->getAffectedRows();
    }

    /**
     * UPDATE/DELETE usando os where montados. Bloqueia a operação sem where (ver allowMassOperation()).
     *
     * @param string $operacao Nome da operação, para a mensagem de erro.
     * @param callable(): (object|null) $montarQuery Devolve o query (null = nada a fazer, devolve 0).
     * @param string $mensagemErro Início da mensagem de erro.
     * @return int Linhas afetadas.
     * @throws LogicException Se não houver where e a operação em massa não foi liberada.
     * @throws RuntimeException Em erro do banco.
     */
    protected function executarEscritaEmMassa($operacao, callable $montarQuery, $mensagemErro)
    {
        $this->garantirFiltroParaOperacaoEmMassa($operacao);

        return $this->executarEResetar(function () use ($montarQuery) {
            $query = $montarQuery();

            if ($query === null) {
                return 0;
            }

            $this->montarWheres($query);

            // Mesma regra das leituras: com softDeletes, linhas já excluídas ficam de fora (salvo withTrashed()).
            if ($this->softDeletes && !$this->withTrashed) {
                $query->where($this->db->quoteName($this->deletedAtColumn) . ' IS NULL');
            }

            return $this->executarEscrita($query);
        }, $mensagemErro);
    }

    /**
     * Insere um registro e devolve a linha criada.
     *
     * Só grava colunas existentes na tabela e permitidas por fillable/guarded; preenche timestamps.
     * Devolve null se a tabela não tiver chave primária para reler o registro.
     *
     * @param array<string, mixed> $dados [coluna => valor].
     * @return object|null Registro criado (com casts).
     * @throws RuntimeException Em erro do banco.
     *
     * @example OrmTables::table('#__pedidos')->create(['cliente_id' => 5, 'total' => 99.9]);
     */
    public function create(array $dados)
    {
        return $this->executar(function () use ($dados) {
            $dados = $this->prepararDadosParaGravar($dados, true);

            $id = $this->isPostgres()
                ? $this->inserirComReturning($dados)
                : $this->inserirComInsertObject($dados);

            return $this->find($id);
        }, 'Erro ao criar registro');
    }

    /**
     * INSERT via insertObject() do Joomla (MySQL).
     *
     * @param array<string, mixed> $dados
     * @return int|string|null Id gerado.
     */
    protected function inserirComInsertObject(array $dados)
    {
        $objeto = (object) $dados;

        $this->db->insertObject(
            $this->table,
            $objeto,
            $this->primaryKey
        );

        return $objeto->{$this->primaryKey};
    }

    /**
     * INSERT ... RETURNING id (PostgreSQL), que funciona também em colunas IDENTITY.
     *
     * @param array<string, mixed> $dados
     * @return mixed Id gerado.
     */
    protected function inserirComReturning(array $dados)
    {
        $sql = 'INSERT INTO ' . $this->db->quoteName($this->table);

        if (empty($dados)) {
            $sql .= ' DEFAULT VALUES';
        } else {
            $sql .= ' (' .
                implode(', ', array_map([$this->db, 'quoteName'], array_keys($dados))) .
                ') VALUES (' .
                implode(', ', array_map([$this, 'valorSql'], $dados)) .
                ')';
        }

        $this->db->setQuery(
            $sql . ' RETURNING ' . $this->db->quoteName($this->primaryKey)
        );

        return $this->db->loadResult();
    }

    /**
     * Cria vários registros dentro de uma transação (tudo ou nada), um INSERT por linha.
     *
     * @param array<int, array<string, mixed>> $listaDeDados Uma lista de [coluna => valor].
     * @return array<int, object|null> Registros criados, na ordem.
     * @throws RuntimeException Em erro do banco (a transação é desfeita).
     */
    public function createMany(array $listaDeDados)
    {
        return $this->executar(function () use ($listaDeDados) {
            return DbTransactionHelper::run(
                function () use ($listaDeDados) {
                    $criados = [];

                    foreach ($listaDeDados as $dados) {
                        $criados[] = $this->create($dados);
                    }

                    return $criados;
                },
                ['retries' => 0, 'connection' => $this->db]
            );
        }, 'Erro ao criar múltiplos registros');
    }

    /**
     * Grava várias linhas num único INSERT multi-linha e devolve quantas foram gravadas.
     *
     * Não relê os registros, então funciona em tabela sem chave primária. Cada linha segue as regras do
     * create() (colunas válidas, fillable, guarded, timestamps, casts); as colunas são a união das
     * chaves de todas as linhas e a ausente vai como NULL. Não abre transação nem divide a lista
     * (lotes enormes podem passar do max_allowed_packet do MySQL).
     *
     * @param array<int, array<string, mixed>|object> $linhas Lista de linhas.
     * @return int Linhas gravadas (0 para lista vazia).
     * @throws RuntimeException Em erro do banco.
     *
     * @example OrmTables::table('#__logs')->insertMany([['msg' => 'a'], ['msg' => 'b']]);
     */
    public function insertMany(array $linhas)
    {
        if (empty($linhas)) {
            return 0;
        }

        return $this->executar(function () use ($linhas) {
            $preparadas = [];
            $colunas = [];

            foreach ($linhas as $linha) {
                $dados = $this->prepararDadosParaGravar((array) $linha, true);

                foreach (array_keys($dados) as $coluna) {
                    if (!isset($colunas[$coluna])) {
                        $colunas[$coluna] = true;
                    }
                }

                $preparadas[] = $dados;
            }

            if (empty($colunas)) {
                return 0;
            }

            $colunas = array_keys($colunas);
            $valores = [];

            foreach ($preparadas as $dados) {
                $linhaSql = [];

                foreach ($colunas as $coluna) {
                    $linhaSql[] = array_key_exists($coluna, $dados)
                        ? $this->valorSql($dados[$coluna])
                        : 'NULL';
                }

                $valores[] = '(' . implode(', ', $linhaSql) . ')';
            }

            $sql = 'INSERT INTO ' . $this->db->quoteName($this->table) .
                ' (' . implode(', ', array_map([$this->db, 'quoteName'], $colunas)) . ')' .
                ' VALUES ' . implode(', ', $valores);

            $this->db->setQuery($sql);
            $this->db->execute();

            $afetadas = (int) $this->db->getAffectedRows();

            return $afetadas > 0 ? $afetadas : count($preparadas);
        }, 'Erro ao gravar registros em lote');
    }

    /**
     * Devolve o primeiro registro que atende às condições ou cria um com condições + dados adicionais.
     *
     * @param array<string, mixed> $condicoes [coluna => valor] para procurar (e gravar, se criar).
     * @param array<string, mixed> $dadosAdicionais Colunas extras gravadas só na criação.
     * @return object|null
     */
    public function firstOrCreate(
        array $condicoes,
        array $dadosAdicionais = []
    ) {
        $this->newQuery();

        foreach ($condicoes as $coluna => $valor) {
            $this->where($coluna, $valor);
        }

        $registroExistente = $this->first();

        if ($registroExistente !== null) {
            return $registroExistente;
        }

        return $this->create(
            array_merge($condicoes, $dadosAdicionais)
        );
    }

    /**
     * Atualiza o primeiro registro que atende às condições ou cria um novo com condições + dados.
     *
     * @param array<string, mixed> $condicoes [coluna => valor] para procurar.
     * @param array<string, mixed> $dados Colunas a gravar.
     * @return object|null Registro atualizado ou criado.
     */
    public function updateOrCreate(array $condicoes, array $dados)
    {
        $this->newQuery();

        foreach ($condicoes as $coluna => $valor) {
            $this->where($coluna, $valor);
        }

        $registroExistente = $this->first();

        if ($registroExistente === null) {
            return $this->create(array_merge($condicoes, $dados));
        }

        $this->newQuery();

        return $this->update(
            (int) $registroExistente->{$this->primaryKey},
            $dados
        );
    }

    /**
     * Atualiza um registro pela chave primária e devolve a linha atualizada.
     *
     * Só grava colunas permitidas; preenche updatedAtColumn quando timestamps está ligado.
     *
     * @param int|string $id Chave primária.
     * @param array<string, mixed> $dados [coluna => valor].
     * @return object|null
     * @throws RuntimeException Em erro do banco.
     *
     * @example OrmTables::table('#__pedidos')->update(10, ['status' => 'pago']);
     */
    public function update($id, array $dados)
    {
        return $this->executar(function () use ($id, $dados) {
            $dados = $this->prepararDadosParaGravar($dados, false);

            if (!empty($dados)) {
                $query = $this->aplicarSet($this->novaQueryUpdate(), $dados);

                $this->executarEscrita($this->whereChavePrimaria($query, $id));
            }

            return $this->find($id);
        }, 'Erro ao atualizar registro');
    }

    /**
     * UPDATE em todas as linhas que atendem aos where montados.
     *
     * Com softDeletes, linhas já excluídas ficam de fora; use withTrashed() para incluí-las.
     * Sem where lança LogicException, a menos que allowMassOperation() tenha sido chamado.
     *
     * @param array<string, mixed> $dados [coluna => valor].
     * @return int Linhas afetadas.
     * @throws LogicException Se não houver where e a operação em massa não foi liberada.
     * @throws RuntimeException Em erro do banco.
     *
     * @example OrmTables::table('#__pedidos')->where('status', 'novo')->updateWhere(['status' => 'pago']);
     */
    public function updateWhere(array $dados)
    {
        return $this->executarEscritaEmMassa('updateWhere', function () use ($dados) {
            $dados = $this->prepararDadosParaGravar($dados, false);

            return empty($dados)
                ? null
                : $this->aplicarSet($this->novaQueryUpdate(), $dados);
        }, 'Erro ao atualizar registros');
    }

    /**
     * Soma (ou subtrai, se negativo) uma quantidade na coluna de um registro, direto no banco.
     *
     * @param int|string $id Chave primária.
     * @param string $coluna
     * @param int $quantidade Pode ser negativa.
     * @param string $verbo 'incrementar' ou 'decrementar', para a mensagem de erro.
     * @return object|null Registro atualizado.
     */
    protected function somarNaColuna($id, $coluna, $quantidade, $verbo)
    {
        return $this->executar(function () use ($id, $coluna, $quantidade) {
            $query = $this->novaQueryUpdate()->set(
                $this->db->quoteName($coluna) .
                ' = ' .
                $this->db->quoteName($coluna) .
                ($quantidade < 0 ? ' - ' : ' + ') .
                abs($quantidade)
            );

            $this->executarEscrita($this->whereChavePrimaria($query, $id));

            return $this->find($id);
        }, 'Erro ao ' . $verbo . ' coluna ' . $coluna);
    }

    /**
     * Soma na coluna de um registro (UPDATE coluna = coluna + n).
     *
     * @param int|string $id Chave primária.
     * @param string $coluna
     * @param int $quantidade
     * @return object|null Registro atualizado.
     */
    public function increment($id, $coluna, $quantidade = 1)
    {
        return $this->somarNaColuna($id, $coluna, (int) $quantidade, 'incrementar');
    }

    /**
     * Subtrai da coluna de um registro (UPDATE coluna = coluna - n).
     *
     * @param int|string $id Chave primária.
     * @param string $coluna
     * @param int $quantidade
     * @return object|null Registro atualizado.
     */
    public function decrement($id, $coluna, $quantidade = 1)
    {
        return $this->somarNaColuna($id, $coluna, -(int) $quantidade, 'decrementar');
    }

    /**
     * Atualiza só updatedAtColumn do registro. Sem timestamps, apenas devolve o registro.
     *
     * @param int|string $id Chave primária.
     * @return object|null
     */
    public function touch($id)
    {
        if (!$this->timestamps) {
            return $this->find($id);
        }

        return $this->update($id, []);
    }

    /**
     * Query de "exclusão": DELETE, ou UPDATE que preenche deletedAtColumn quando softDeletes está ligado.
     *
     * @return object Query do Joomla.
     */
    protected function novaQueryExclusao()
    {
        if (!$this->softDeletes) {
            return $this->novaQueryDelete();
        }

        return $this->aplicarSet(
            $this->novaQueryUpdate(),
            [$this->deletedAtColumn => DateHelper::nowSql()]
        );
    }

    /**
     * Exclui um registro pela chave primária (soft delete se softDeletes estiver ligado).
     *
     * Devolve true mesmo que nenhum registro tenha sido afetado.
     *
     * @param int|string $id Chave primária.
     * @return bool
     * @throws RuntimeException Em erro do banco.
     */
    public function delete($id)
    {
        return $this->executar(function () use ($id) {
            $this->executarEscrita(
                $this->whereChavePrimaria($this->novaQueryExclusao(), $id)
            );

            return true;
        }, 'Erro ao excluir registro');
    }

    /**
     * Exclui todas as linhas que atendem aos where montados (soft delete se softDeletes estiver ligado).
     *
     * Com softDeletes, linhas já excluídas ficam de fora (a data de exclusão delas não muda); withTrashed() as inclui.
     * Sem where lança LogicException, a menos que allowMassOperation() tenha sido chamado.
     *
     * @return int Linhas afetadas.
     * @throws LogicException Se não houver where e a operação em massa não foi liberada.
     * @throws RuntimeException Em erro do banco.
     */
    public function deleteWhere()
    {
        return $this->executarEscritaEmMassa('deleteWhere', function () {
            return $this->novaQueryExclusao();
        }, 'Erro ao excluir registros');
    }

    /**
     * Restaura um registro excluído com soft delete (deletedAtColumn volta a NULL).
     * Sem softDeletes, apenas devolve o registro.
     *
     * @param int|string $id Chave primária.
     * @return object|null
     */
    public function restore($id)
    {
        if (!$this->softDeletes) {
            return $this->find($id);
        }

        return $this->executar(function () use ($id) {
            $query = $this->aplicarSet(
                $this->novaQueryUpdate(),
                [$this->deletedAtColumn => null]
            );

            $this->executarEscrita($this->whereChavePrimaria($query, $id));

            return $this->find($id);
        }, 'Erro ao restaurar registro');
    }

    /**
     * Exclui definitivamente (DELETE de verdade), ignorando softDeletes.
     *
     * @param int|string $id Chave primária.
     * @return bool
     * @throws RuntimeException Em erro do banco.
     */
    public function forceDelete($id)
    {
        return $this->executar(function () use ($id) {
            $this->executarEscrita(
                $this->whereChavePrimaria($this->novaQueryDelete(), $id)
            );

            return true;
        }, 'Erro ao excluir definitivamente o registro');
    }

    /**
     * Executa o callback em uma transação na conexão deste model (commit ao terminar, rollback se lançar).
     *
     * $opcoes é repassado ao DbTransactionHelper::run(). Por padrão não há retry; passe ['retries' => N]
     * só se o callback puder ser reexecutado com segurança (sem e-mails, chamadas HTTP etc.).
     *
     * @param callable(static $orm): mixed $callback Recebe este model.
     * @param array{retries?: int, audit_event?: string, context?: array<string, mixed>} $opcoes Opções do DbTransactionHelper::run() ('connection' é sempre a deste model).
     * @return mixed O que o callback devolver.
     * @throws RuntimeException Código 500, com a exceção original em getPrevious().
     */
    public function transaction(callable $callback, array $opcoes = [])
    {
        $opcoes += ['retries' => 0];

        // A transação é sempre na conexão deste model.
        $opcoes['connection'] = $this->db;

        try {
            return DbTransactionHelper::run(
                function () use ($callback) {
                    return $callback($this);
                },
                $opcoes
            );
        } catch (Throwable $e) {
            throw new RuntimeException(
                'Erro durante transação na tabela ' .
                $this->table .
                ': ' . $e->getMessage(),
                500,
                $e
            );
        }
    }

    /**
     * SQL escrito à mão, na conexão deste model, para o que o builder não cobre. Devolve todas as linhas.
     *
     * Os valores vão SEMPRE em $bindings. Placeholders posicionais (?) ou nomeados (:nome), sem misturar.
     * Array vira lista para IN (vazio lança); null vira NULL, bool 1/0, DateTimeInterface 'Y-m-d H:i:s'.
     * #__ vira o prefixo do Joomla. Não usa os where/select/join montados nem aplica casts.
     *
     * @param string $sql SQL com ? ou :nome.
     * @param array<int|string, mixed> $bindings Valores dos placeholders.
     * @return array<int, object>
     * @throws InvalidArgumentException Se SQL/bindings forem inconsistentes.
     * @throws RuntimeException Em erro do banco.
     *
     * @example $orm->raw('SELECT * FROM #__pedidos WHERE status = ? AND total > ?', ['pago', 100]);
     */
    public function raw($sql, array $bindings = [])
    {
        return $this->executarRaw($sql, $bindings, function () {
            return $this->db->loadObjectList();
        });
    }

    /**
     * Primeira linha (objeto) do SQL raw ou null. Não adiciona LIMIT: coloque no SQL.
     *
     * @param string $sql SQL com ? ou :nome.
     * @param array<int|string, mixed> $bindings Valores dos placeholders.
     * @return object|null
     * @throws InvalidArgumentException Se SQL/bindings forem inconsistentes.
     * @throws RuntimeException Em erro do banco.
     */
    public function rawFirst($sql, array $bindings = [])
    {
        return $this->executarRaw($sql, $bindings, function () {
            return $this->db->loadObject();
        });
    }

    /**
     * Primeira coluna da primeira linha do SQL raw, ou null.
     *
     * @param string $sql SQL com ? ou :nome.
     * @param array<int|string, mixed> $bindings Valores dos placeholders.
     * @return mixed Valor do banco (normalmente string) ou null.
     * @throws InvalidArgumentException Se SQL/bindings forem inconsistentes.
     * @throws RuntimeException Em erro do banco.
     */
    public function rawValue($sql, array $bindings = [])
    {
        return $this->executarRaw($sql, $bindings, function () {
            return $this->db->loadResult();
        });
    }

    /**
     * Executa INSERT/UPDATE/DELETE/DDL em SQL raw.
     *
     * @param string $sql SQL com ? ou :nome.
     * @param array<int|string, mixed> $bindings Valores dos placeholders.
     * @return int Linhas afetadas.
     * @throws InvalidArgumentException Se SQL/bindings forem inconsistentes.
     * @throws RuntimeException Em erro do banco.
     */
    public function rawExecute($sql, array $bindings = [])
    {
        return $this->executarRaw($sql, $bindings, function () {
            $this->db->execute();

            return (int) $this->db->getAffectedRows();
        });
    }

    /**
     * SQL final com os bindings aplicados, sem executar. Útil para depurar.
     *
     * @param string $sql SQL com ? ou :nome.
     * @param array<int|string, mixed> $bindings Valores dos placeholders.
     * @return string
     * @throws InvalidArgumentException Se SQL/bindings forem inconsistentes.
     */
    public function rawSql($sql, array $bindings = [])
    {
        return $this->aplicarBindings($sql, $bindings);
    }

    /**
     * Aplica os bindings, prepara o SQL no driver e chama $carregar para ler o resultado.
     *
     * @param string $sql
     * @param array<int|string, mixed> $bindings
     * @param callable(): mixed $carregar Lê o resultado (loadObjectList, loadResult...).
     * @return mixed
     * @throws InvalidArgumentException Se SQL/bindings forem inconsistentes.
     * @throws RuntimeException Em erro do banco.
     */
    protected function executarRaw($sql, array $bindings, callable $carregar)
    {
        $sql = $this->aplicarBindings($sql, $bindings);

        try {
            $this->db->setQuery($sql);

            return $carregar();
        } catch (Throwable $e) {
            throw new RuntimeException(
                'Erro ao executar SQL raw: ' . $e->getMessage(),
                500,
                $e
            );
        }
    }

    /**
     * Troca ? e :nome pelos valores escapados, ignorando strings, identificadores, comentários e '::'.
     *
     * @param string $sql
     * @param array<int|string, mixed> $bindings
     * @return string SQL final.
     * @throws InvalidArgumentException Se o SQL for vazio, misturar estilos ou faltar/sobrar binding.
     */
    protected function aplicarBindings($sql, array $bindings)
    {
        $sql = trim((string) $sql);

        if ($sql === '') {
            throw new InvalidArgumentException('O SQL raw não pode ser vazio.');
        }

        $posicionais = [];
        $nomeados = [];

        foreach ($bindings as $chave => $valor) {
            if (is_int($chave)) {
                $posicionais[] = $valor;
            } else {
                $nomeados[ltrim($chave, ':')] = $valor;
            }
        }

        if (!empty($posicionais) && !empty($nomeados)) {
            throw new InvalidArgumentException(
                'Use bindings posicionais (?) ou nomeados (:nome), não os dois.'
            );
        }

        $resultado = '';
        $tamanho = strlen($sql);
        $indicePosicional = 0;
        $nomesUsados = [];

        for ($i = 0; $i < $tamanho; $i++) {
            $caractere = $sql[$i];
            $proximo = $i + 1 < $tamanho ? $sql[$i + 1] : '';

            // Strings e identificadores entre aspas: copia sem interpretar.
            if ($caractere === "'" || $caractere === '"' || $caractere === '`') {
                $fim = $this->fimDoLiteral($sql, $i, $caractere);
                $resultado .= substr($sql, $i, $fim - $i + 1);
                $i = $fim;
                continue;
            }

            // Comentário de linha: -- até o fim da linha.
            if ($caractere === '-' && $proximo === '-') {
                $fim = strpos($sql, "\n", $i);
                $fim = $fim === false ? $tamanho - 1 : $fim;
                $resultado .= substr($sql, $i, $fim - $i + 1);
                $i = $fim;
                continue;
            }

            // Comentário de bloco: /* ... */
            if ($caractere === '/' && $proximo === '*') {
                $fim = strpos($sql, '*/', $i + 2);
                $fim = $fim === false ? $tamanho - 1 : $fim + 1;
                $resultado .= substr($sql, $i, $fim - $i + 1);
                $i = $fim;
                continue;
            }

            if ($caractere === '?') {
                if (!array_key_exists($indicePosicional, $posicionais)) {
                    throw new InvalidArgumentException(
                        'O SQL raw tem mais placeholders ? do que bindings (' .
                        count($posicionais) . ' informados).'
                    );
                }

                $resultado .= $this->valorSqlRaw($posicionais[$indicePosicional], '#' . ($indicePosicional + 1));
                $indicePosicional++;
                continue;
            }

            // :: é cast do PostgreSQL, não placeholder.
            if ($caractere === ':' && $proximo === ':') {
                $resultado .= '::';
                $i++;
                continue;
            }

            if ($caractere === ':' && preg_match('/\G:([a-zA-Z_][a-zA-Z0-9_]*)/', $sql, $m, 0, $i)) {
                $nome = $m[1];

                if (!array_key_exists($nome, $nomeados)) {
                    throw new InvalidArgumentException(
                        'Binding :' . $nome . ' usado no SQL raw mas não informado.'
                    );
                }

                $resultado .= $this->valorSqlRaw($nomeados[$nome], ':' . $nome);
                $nomesUsados[$nome] = true;
                $i += strlen($m[0]) - 1;
                continue;
            }

            $resultado .= $caractere;
        }

        if ($indicePosicional < count($posicionais)) {
            throw new InvalidArgumentException(
                'O SQL raw tem ' . $indicePosicional . ' placeholders ? mas ' .
                count($posicionais) . ' bindings foram informados.'
            );
        }

        $naoUsados = array_diff(array_keys($nomeados), array_keys($nomesUsados));

        if (!empty($naoUsados)) {
            throw new InvalidArgumentException(
                'Bindings informados mas não usados no SQL raw: :' .
                implode(', :', $naoUsados) . '.'
            );
        }

        return $resultado;
    }

    /**
     * Posição da aspa que fecha o literal aberto em $inicio (aceita aspa duplicada e escape com barra).
     *
     * @param string $sql
     * @param int $inicio Posição da aspa de abertura.
     * @param string $aspa ', " ou `.
     * @return int
     * @throws InvalidArgumentException Se a aspa não for fechada.
     */
    protected function fimDoLiteral($sql, $inicio, $aspa)
    {
        $tamanho = strlen($sql);

        for ($i = $inicio + 1; $i < $tamanho; $i++) {
            if ($sql[$i] === '\\' && $aspa !== '`') {
                $i++;
                continue;
            }

            if ($sql[$i] !== $aspa) {
                continue;
            }

            if ($i + 1 < $tamanho && $sql[$i + 1] === $aspa) {
                $i++;
                continue;
            }

            return $i;
        }

        throw new InvalidArgumentException(
            'O SQL raw tem uma aspa ' . $aspa . ' sem fechamento.'
        );
    }

    /**
     * Converte um binding do SQL raw em literal: array vira lista, int/float vão sem aspas,
     * DateTimeInterface vira 'Y-m-d H:i:s', o resto passa por valorSql().
     *
     * @param mixed $valor
     * @param string $placeholder Nome do placeholder, para a mensagem de erro.
     * @return string
     * @throws InvalidArgumentException Para array vazio, array aninhado ou objeto sem __toString.
     */
    protected function valorSqlRaw($valor, $placeholder)
    {
        if (is_array($valor)) {
            if (empty($valor)) {
                throw new InvalidArgumentException(
                    'O binding ' . $placeholder . ' é um array vazio; IN () é SQL inválido.'
                );
            }

            return implode(', ', array_map(function ($item) use ($placeholder) {
                if (is_array($item)) {
                    throw new InvalidArgumentException(
                        'O binding ' . $placeholder . ' não aceita array dentro de array.'
                    );
                }

                return $this->valorSqlRaw($item, $placeholder);
            }, $valor));
        }

        if (is_int($valor) || (is_float($valor) && is_finite($valor))) {
            return (string) $valor;
        }

        if ($valor instanceof DateTimeInterface) {
            return $this->db->quote($valor->format('Y-m-d H:i:s'));
        }

        if (is_object($valor) && !method_exists($valor, '__toString')) {
            throw new InvalidArgumentException(
                'O binding ' . $placeholder . ' recebeu um objeto ' .
                get_class($valor) . ' que não pode virar texto.'
            );
        }

        return $this->valorSql(is_object($valor) ? (string) $valor : $valor);
    }

        /**
         * Remove todos os registros da tabela e reinicia o auto incremento.
         *
         * ATENÇÃO:
         * - TRUNCATE TABLE é destrutivo.
         * - Em MySQL, executa commit implícito: não volta com rollback e
         *   confirma a transação que estiver aberta.
         * - Em PostgreSQL, é transacional e reinicia o id (RESTART IDENTITY).
         * - Não deve ser tratado como operação com rollback.
         *
         * @param bool $confirmar Deve ser obrigatoriamente true.
         * @return array{success: bool, tabela: string, registros_removidos_estimados: int}
         * @throws InvalidArgumentException Se $confirmar não for true ou o nome da tabela for inválido.
         * @throws RuntimeException Se a tabela não existir ou o banco falhar.
         */
        public function truncate($confirmar = false)
        {
            if ($confirmar !== true) {
                throw new InvalidArgumentException(
                    'Para truncar a tabela, informe true como confirmação explícita.'
                );
            }

            $tabela = trim((string) $this->table);

            if ($tabela === '') {
                throw new InvalidArgumentException(
                    'A tabela para truncamento não foi informada.'
                );
            }

            if (
                !preg_match(
                    '/^(?:#__)?[a-zA-Z0-9_]+(?:\.[a-zA-Z0-9_]+)?$/',
                    $tabela
                )
            ) {
                throw new InvalidArgumentException(
                    'Nome de tabela inválido para truncamento.'
                );
            }

            try {
                $tabelaExiste = $this->db->getTableColumns(
                    $tabela,
                    false
                );

                if (empty($tabelaExiste)) {
                    throw new RuntimeException(
                        'A tabela informada não existe ou não possui colunas acessíveis: ' .
                        $tabela
                    );
                }

                $quantidadeAntes = 0;

                try {
                    $queryCount = $this->db
                        ->getQuery(true)
                        ->select('COUNT(*)')
                        ->from($this->db->quoteName($tabela));

                    $this->db->setQuery($queryCount);

                    $quantidadeAntes = (int) $this->db->loadResult();
                } catch (Throwable $countError) {

                }


                $sql = 'TRUNCATE TABLE ' .
                    $this->db->quoteName($tabela);

                // No PostgreSQL a sequence do id só reinicia se pedido.
                if ($this->isPostgres()) {
                    $sql .= ' RESTART IDENTITY';
                }

                $this->db->setQuery($sql);
                $this->db->execute();

                $this->newQuery();

                $resultado = array(
                    'success' => true,
                    'tabela' => $tabela,
                    'registros_removidos_estimados' => $quantidadeAntes
                );


                return $resultado;
            } catch (Throwable $e) {

                throw new RuntimeException(
                    'Não foi possível truncar a tabela ' .
                    $tabela . ': ' .
                    $e->getMessage(),
                    500,
                    $e
                );
            }
        }
}
