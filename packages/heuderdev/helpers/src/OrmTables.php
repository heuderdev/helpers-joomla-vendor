<?php

// Bloqueia só o acesso direto pela URL; carrega no Joomla, Laravel ou PHP puro.
if (!defined('_JEXEC') && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    die('Acesso restrito.');
}

require_once __DIR__ . '/OrmBase.php';

/**
 * Ponto de entrada do ORM sem model: consulta qualquer tabela (OrmTables::table('#__x')),
 * guarda instâncias com nome e executa SQL raw.
 *
 * @see docs/orm-tables.html
 */
class OrmTables
{
	protected static $instancias = [];

	/**
	 * Nova consulta (OrmBase) para a tabela.
	 *
	 * @param string $table Nome da tabela; #__ é trocado pelo prefixo do Joomla.
	 * @param array<string, mixed> $opcoes Opções do OrmBase: 'connection' (string, conexão do DbConnectionHelper),
	 *                                     'primaryKey', 'timestamps', 'createdAtColumn', 'updatedAtColumn', 'softDeletes',
	 *                                     'deletedAtColumn', 'casts', 'fillable', 'guarded'.
	 * @return OrmBase
	 * @throws InvalidArgumentException Se $table estiver vazia.
	 *
	 * @example OrmTables::table('#__pedidos')->where('status', 'pago')->get();
	 */
	public static function table($table, array $opcoes = [])
	{
		$table = trim((string) $table);

		if ($table === '') {
			throw new InvalidArgumentException(
				'O nome da tabela é obrigatório.'
			);
		}

		return new OrmBase($table, $opcoes);
	}

	/**
	 * Alias de table().
	 *
	 * @param string $table Nome da tabela; #__ é trocado pelo prefixo do Joomla.
	 * @param array<string, mixed> $opcoes Mesmas opções de table().
	 * @return OrmBase
	 * @throws InvalidArgumentException Se $table estiver vazia.
	 */
	public static function make($table, array $opcoes = [])
	{
		return self::table($table, $opcoes);
	}

	/**
	 * Cópia da instância registrada com este nome; se não existir e $table vier, registra antes.
	 *
	 * Cada chamada devolve um clone: filtros de uma consulta não vazam para a próxima.
	 *
	 * @param string $nome Nome da instância.
	 * @param string|null $table Tabela, para registrar na primeira chamada.
	 * @param array<string, mixed> $opcoes Mesmas opções de table().
	 * @return OrmBase
	 * @throws InvalidArgumentException Se $nome estiver vazio, ou se a instância não existir e $table não vier.
	 *
	 * @example OrmTables::get('pedidos', '#__loja_pedidos')->where('id', 5)->first();
	 */
	public static function get($nome, $table = null, array $opcoes = [])
	{
		$nome = trim((string) $nome);

		if ($nome === '') {
			throw new InvalidArgumentException(
				'O nome da instância ORM é obrigatório.'
			);
		}

		if (isset(self::$instancias[$nome])) {
			return clone self::$instancias[$nome];
		}

		if ($table === null || trim((string) $table) === '') {
			throw new InvalidArgumentException(
				'A tabela deve ser informada ao registrar a instância ORM "' . $nome . '".'
			);
		}

		self::register($nome, $table, $opcoes);

		return clone self::$instancias[$nome];
	}

	/**
	 * Registra (ou substitui) uma instância com nome e devolve uma cópia dela.
	 *
	 * @param string $nome Nome da instância.
	 * @param string $table Nome da tabela; #__ é trocado pelo prefixo do Joomla.
	 * @param array<string, mixed> $opcoes Mesmas opções de table().
	 * @return OrmBase
	 * @throws InvalidArgumentException Se $nome ou $table estiverem vazios.
	 */
	public static function register($nome, $table, array $opcoes = [])
	{
		$nome = trim((string) $nome);
		$table = trim((string) $table);

		if ($nome === '') {
			throw new InvalidArgumentException(
				'O nome da instância ORM é obrigatório.'
			);
		}

		if ($table === '') {
			throw new InvalidArgumentException(
				'O nome da tabela é obrigatório.'
			);
		}

		self::$instancias[$nome] = new OrmBase($table, $opcoes);

		return clone self::$instancias[$nome];
	}

	/**
	 * Confere se há uma instância registrada com este nome.
	 *
	 * @param string $nome Nome da instância.
	 * @return bool
	 */
	public static function has($nome)
	{
		return isset(self::$instancias[(string) $nome]);
	}

	/**
	 * Remove a instância registrada com este nome.
	 *
	 * @param string $nome Nome da instância.
	 * @return bool false se não havia instância com este nome.
	 */
	public static function forget($nome)
	{
		$nome = trim((string) $nome);

		if (! isset(self::$instancias[$nome])) {
			return false;
		}

		unset(self::$instancias[$nome]);

		return true;
	}

	/**
	 * Remove todas as instâncias registradas.
	 *
	 * @return void
	 */
	public static function flush()
	{
		self::$instancias = [];
	}

	/**
	 * Nomes das instâncias registradas.
	 *
	 * @return string[]
	 */
	public static function all()
	{
		return array_keys(self::$instancias);
	}

	/**
	 * Executa SQL raw sem tabela nem model e devolve as linhas.
	 *
	 * Mesmas regras de bindings do OrmBase::raw() (? posicional ou :nome; array vira lista para IN).
	 * Conexão diferente: ['connection' => 'erp'] em $opcoes.
	 *
	 * @param string $sql SQL com #__ e marcadores ? ou :nome.
	 * @param array<int|string, mixed> $bindings Valores dos marcadores.
	 * @param array<string, mixed> $opcoes Ex.: ['connection' => 'erp'].
	 * @return array<int, object> Linhas como objetos.
	 * @throws RuntimeException Se o SQL falhar.
	 *
	 * @example OrmTables::raw('SELECT * FROM #__pedidos WHERE status = ?', ['pago']);
	 */
	public static function raw($sql, array $bindings = [], array $opcoes = [])
	{
		return self::semTabela($opcoes)->raw($sql, $bindings);
	}

	/**
	 * Primeira linha do SQL raw, ou null. Não acrescenta LIMIT: coloque no SQL.
	 *
	 * @param string $sql SQL com #__ e marcadores ? ou :nome.
	 * @param array<int|string, mixed> $bindings Valores dos marcadores.
	 * @param array<string, mixed> $opcoes Ex.: ['connection' => 'erp'].
	 * @return object|null
	 * @throws RuntimeException Se o SQL falhar.
	 */
	public static function rawFirst($sql, array $bindings = [], array $opcoes = [])
	{
		return self::semTabela($opcoes)->rawFirst($sql, $bindings);
	}

	/**
	 * Primeira coluna da primeira linha do SQL raw, ou null.
	 *
	 * @param string $sql SQL com #__ e marcadores ? ou :nome.
	 * @param array<int|string, mixed> $bindings Valores dos marcadores.
	 * @param array<string, mixed> $opcoes Ex.: ['connection' => 'erp'].
	 * @return mixed
	 * @throws RuntimeException Se o SQL falhar.
	 */
	public static function rawValue($sql, array $bindings = [], array $opcoes = [])
	{
		return self::semTabela($opcoes)->rawValue($sql, $bindings);
	}

	/**
	 * Executa INSERT/UPDATE/DELETE/DDL raw e devolve as linhas afetadas.
	 *
	 * @param string $sql SQL com #__ e marcadores ? ou :nome.
	 * @param array<int|string, mixed> $bindings Valores dos marcadores.
	 * @param array<string, mixed> $opcoes Ex.: ['connection' => 'erp'].
	 * @return int Linhas afetadas.
	 * @throws RuntimeException Se o SQL falhar.
	 */
	public static function rawExecute($sql, array $bindings = [], array $opcoes = [])
	{
		return self::semTabela($opcoes)->rawExecute($sql, $bindings);
	}

	/**
	 * SQL final com os bindings aplicados, sem executar (para depurar).
	 *
	 * @param string $sql SQL com #__ e marcadores ? ou :nome.
	 * @param array<int|string, mixed> $bindings Valores dos marcadores.
	 * @param array<string, mixed> $opcoes Ex.: ['connection' => 'erp'].
	 * @return string
	 */
	public static function rawSql($sql, array $bindings = [], array $opcoes = [])
	{
		return self::semTabela($opcoes)->rawSql($sql, $bindings);
	}

	/*
	 * Os métodos raw não usam a tabela da instância; o nome abaixo só
	 * satisfaz o construtor do OrmBase.
	 */
	protected static function semTabela(array $opcoes)
	{
		return new OrmBase('__sql_raw__', $opcoes);
	}
}
