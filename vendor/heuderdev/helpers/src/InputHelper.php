<?php

defined('_JEXEC') or die;

/**
 * Lê e filtra a entrada da requisição (GET, POST, JSON, arquivos, servidor) com tipos seguros e valor padrão.
 *
 * Campo ausente ou inválido devolve $default; os métodos não lançam (erros vão para o log 'input_helper').
 * Requisições com corpo JSON são lidas pelos mesmos métodos, sem mudar o código.
 *
 * @see docs/input-helper.html
 */
class InputHelper
{
    private static $logCategory = 'input_helper';

    /*
     * Joomla 4+: getInput(). O acesso direto a $app->input está obsoleto
     * e deve deixar de existir; no Joomla 3 é a única forma.
     */
    private static function input()
    {
        $app = JFactory::getApplication();

        return method_exists($app, 'getInput')
            ? $app->getInput()
            : $app->input;
    }

    private static function log($method, Throwable $error)
    {
        JLog::add(
            '[' . $method . '] ' .
            $error->getMessage() .
            ' | Arquivo: ' . $error->getFile() .
            ' | Linha: ' . $error->getLine(),
            JLog::ERROR,
            self::$logCategory
        );
    }

    private static $missing = null;

    private static function sourceName($source)
    {
        return strtolower(trim((string) $source));
    }

    private static function source($source = 'request')
    {
        $input = self::input();

        switch (self::sourceName($source)) {
            case 'get':
                return $input->get;

            case 'post':
                return $input->post;

            case 'files':
                return $input->files;

            case 'server':
                return $input->server;

            case 'cookie':
                return $input->cookie;

            // Corpo da requisição em JSON (fetch/axios com application/json).
            case 'json':
                return $input->json;

            case 'request':
            default:
                return $input;
        }
    }

    /*
     * Marcador de "campo não enviado". Permite diferenciar um campo
     * ausente de um campo enviado vazio ('') ou com valor 0.
     */
    private static function missing()
    {
        if (self::$missing === null) {
            self::$missing = new stdClass();
        }

        return self::$missing;
    }

    private static function existsIn($sourceObject, $name)
    {
        $missing = self::missing();

        return $sourceObject->get($name, $missing, 'raw') !== $missing;
    }

    private static function isJsonBody()
    {
        $contentType = (string) self::source('server')->get('CONTENT_TYPE', '', 'string');

        if ($contentType === '') {
            $contentType = (string) self::source('server')->get('HTTP_CONTENT_TYPE', '', 'string');
        }

        return stripos($contentType, 'json') !== false;
    }

    /*
     * Fonte onde o campo será lido. Na fonte 'request', se o campo não
     * veio no formulário/query string e o corpo da requisição é JSON,
     * lê do corpo. Assim o mesmo controller atende formulários e
     * requisições fetch() com JSON sem mudar nada.
     */
    private static function resolveSource($name, $source)
    {
        $sourceObject = self::source($source);

        if (self::sourceName($source) !== 'request'
            || self::existsIn($sourceObject, $name)
            || !self::isJsonBody()) {
            return $sourceObject;
        }

        $json = self::source('json');

        return self::existsIn($json, $name) ? $json : $sourceObject;
    }

    /*
     * Valor sem filtro, ou o marcador missing() se o campo não veio.
     */
    private static function rawValue($name, $source)
    {
        $name = self::normalizeName($name);

        return self::resolveSource($name, $source)->get($name, self::missing(), 'raw');
    }

    private static function parseInt($value)
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return floor($value) == $value ? (int) $value : null;
        }

        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return preg_match('/^[+-]?\d+$/', $value) ? (int) $value : null;
    }

    private static function parseFloat($value)
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return preg_match('/^[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?$/', $value)
            ? (float) $value
            : null;
    }

    /*
     * Número digitado por pessoas: aceita "1.234,56", "1,234.56",
     * "10,5", "10.5", "R$ 1.234,56". Com um único ponto e sem vírgula
     * ("1.500"), o ponto é tratado como decimal, como o
     * <input type="number"> envia.
     */
    private static function parseDecimal($value)
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        if (!is_string($value)) {
            return null;
        }

        $value = preg_replace('/R\$|US\$|\$|€|\s|\x{00A0}/u', '', $value);

        if ($value === null || $value === '') {
            return null;
        }

        $comma = strrpos($value, ',');
        $dot = strrpos($value, '.');

        if ($comma !== false && $dot !== false) {
            $thousands = $comma > $dot ? '.' : ',';
            $value = str_replace($thousands, '', $value);
            $value = str_replace(',', '.', $value);
        } elseif ($comma !== false) {
            $value = substr_count($value, ',') > 1
                ? str_replace(',', '', $value)
                : str_replace(',', '.', $value);
        } elseif ($dot !== false && substr_count($value, '.') > 1) {
            $value = str_replace('.', '', $value);
        }

        return is_numeric($value) ? (float) $value : null;
    }

    private static function parseBool($value)
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }

        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);
        $value = function_exists('mb_strtolower')
            ? mb_strtolower($value, 'UTF-8')
            : strtolower($value);

        if (in_array($value, array('1', 'true', 'on', 'yes', 'y', 'sim', 's'), true)) {
            return true;
        }

        if (in_array($value, array('0', 'false', 'off', 'no', 'n', 'nao', 'não', ''), true)) {
            return false;
        }

        return null;
    }

    private static function normalizeName($name)
    {
        $name = trim((string) $name);

        if ($name === '') {
            throw new InvalidArgumentException('Nome do campo de entrada inválido.');
        }

        return $name;
    }

    private static function normalizeString($value, $trim = true)
    {
        if (is_array($value) || is_object($value)) {
            return '';
        }

        $value = (string) $value;

        if ($trim) {
            $value = trim($value);
        }

        return $value;
    }

    private static function get($name, $default = null, $filter = 'cmd', $source = 'request')
    {
        $name = self::normalizeName($name);

        return self::resolveSource($name, $source)->get($name, $default, $filter);
    }

    private static function normalizeArray(array $data)
    {
        $normalized = array();

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $normalized[$key] = self::normalizeArray($value);

                continue;
            }

            if (is_object($value)) {
                $normalized[$key] = self::normalizeArray((array) $value);

                continue;
            }

            $normalized[$key] = $value;
        }

        return $normalized;
    }

    /*
     * Aplica um filtro de texto do Joomla (cmd, word, alnum...). Campo
     * enviado como lista (campo[]=...) devolve o default: sem isso, o
     * (string) do array viraria "Array".
     */
    private static function filtered($method, $name, $default, $source, $filter)
    {
        try {
            $name = self::normalizeName($name);
            $value = self::resolveSource($name, $source)->get($name, $default, $filter);

            if (is_array($value) || is_object($value)) {
                $value = $default;
            }

            return trim((string) $value);
        } catch (Throwable $error) {
            self::log($method, $error);

            return trim((string) $default);
        }
    }

    /**
     * Lê um campo aplicando um filtro do Joomla.
     *
     * @param string $name Nome do campo.
     * @param mixed $default Valor se o campo não vier.
     * @param string $filter Filtro do Joomla; padrão 'cmd'. Aceitos: 'string', 'int', 'uint', 'float', 'bool', 'word', 'alnum', 'cmd', 'base64', 'path', 'username', 'html', 'array', 'raw'.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @return mixed Valor filtrado, ou $default.
     *
     * @example InputHelper::value('ordem', 'id', 'cmd');
     */
    public static function value($name, $default = null, $filter = 'cmd', $source = 'request')
    {
        try {
            return self::get($name, $default, $filter, $source);
        } catch (Throwable $error) {
            self::log(__METHOD__, $error);

            return $default;
        }
    }

    /**
     * Texto filtrado (sem tags HTML), com trim.
     *
     * Lista (campo[]=...) devolve $default.
     *
     * @param string $name Nome do campo.
     * @param string $default Valor se o campo não vier ou for lista.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @param bool $trim Remove espaços das pontas (padrão true).
     * @return string
     *
     * @example $nome = InputHelper::string('nome');
     */
    public static function string($name, $default = '', $source = 'request', $trim = true)
    {
        try {
            $value = self::get($name, $default, 'string', $source);

            // Campo enviado como lista (campo[]=...) não é texto.
            if (is_array($value) || is_object($value)) {
                $value = $default;
            }

            return self::normalizeString($value, $trim);
        } catch (Throwable $error) {
            self::log(__METHOD__, $error);

            return self::normalizeString($default, $trim);
        }
    }

    /**
     * Texto sem nenhum filtro (apenas convertido em string).
     *
     * Não é seguro para imprimir como HTML: escape na saída.
     *
     * @param string $name Nome do campo.
     * @param string $default Valor se o campo não vier ou for lista.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @param bool $trim Remove espaços das pontas (padrão true).
     * @return string
     */
    public static function raw($name, $default = '', $source = 'request', $trim = true)
    {
        try {
            $value = self::get($name, $default, 'raw', $source);

            // Campo enviado como lista (campo[]=...) não é texto.
            if (is_array($value) || is_object($value)) {
                $value = $default;
            }

            return self::normalizeString($value, $trim);
        } catch (Throwable $error) {
            self::log(__METHOD__, $error);

            return self::normalizeString($default, $trim);
        }
    }

    /**
     * Texto livre (observações, descrições) preservando "<" e ">"; remove só caracteres de controle e UTF-8 inválido.
     *
     * NÃO é seguro para imprimir como HTML: escape na saída (htmlspecialchars; JSON já é seguro).
     *
     * @param string $name Nome do campo.
     * @param string $default Valor se o campo não vier.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @param bool $trim Remove espaços das pontas (padrão true).
     * @return string
     */
    public static function text($name, $default = '', $source = 'request', $trim = true)
    {
        try {
            $value = self::rawValue($name, $source);

            if ($value === self::missing() || !is_scalar($value)) {
                return self::normalizeString($default, $trim);
            }

            $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $value);

            if ($value === null) {
                return self::normalizeString($default, $trim);
            }

            return self::normalizeString($value, $trim);
        } catch (Throwable $error) {
            self::log(__METHOD__, $error);

            return self::normalizeString($default, $trim);
        }
    }

    /**
     * HTML vindo de um editor (TinyMCE, CodeMirror...), filtrado pelos "Filtros de texto" da Configuração Global do Joomla.
     *
     * Remove <script> e eventos (onclick...). Sem JComponentHelper (fora do CMS) cai no filtro "html" do Joomla.
     *
     * @param string $name Nome do campo.
     * @param string $default Valor se o campo não vier.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @return string
     */
    public static function html($name, $default = '', $source = 'request')
    {
        try {
            if (class_exists('JComponentHelper') && method_exists('JComponentHelper', 'filterText')) {
                $value = self::rawValue($name, $source);

                if ($value === self::missing() || !is_scalar($value)) {
                    return self::normalizeString($default, false);
                }

                return self::normalizeString(JComponentHelper::filterText((string) $value), false);
            }

            $value = self::get($name, $default, 'html', $source);

            return self::normalizeString($value, false);
        } catch (Throwable $error) {
            self::log(__METHOD__, $error);

            return self::normalizeString($default, false);
        }
    }

    /**
     * Inteiro. Campo ausente, vazio ou inválido ("abc", "12abc") devolve $default.
     *
     * @param string $name Nome do campo.
     * @param int|null $default Valor padrão (0); null diferencia "não informado" de 0.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @return int|null null só se $default for null.
     *
     * @example $id = InputHelper::int('id');
     */
    public static function int($name, $default = 0, $source = 'request')
    {
        try {
            $value = self::parseInt(self::rawValue($name, $source));
        } catch (Throwable $error) {
            self::log(__METHOD__, $error);

            $value = null;
        }

        if ($value === null) {
            return $default === null ? null : (int) $default;
        }

        return $value;
    }

    /**
     * Inteiro maior ou igual a zero. Negativo conta como inválido.
     *
     * @param string $name Nome do campo.
     * @param int|null $default Valor padrão (0); null diferencia "não informado" de 0.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @return int|null null só se $default for null.
     */
    public static function uint($name, $default = 0, $source = 'request')
    {
        $value = self::int($name, null, $source);

        if ($value === null || $value < 0) {
            return $default === null ? null : max(0, (int) $default);
        }

        return $value;
    }

    /**
     * Número no formato de máquina ("10.5", "-3", "1e3"). Para valores digitados por pessoas ("1.234,56") use decimal().
     *
     * @param string $name Nome do campo.
     * @param float|null $default Valor padrão (0.0); null diferencia "não informado" de 0.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @return float|null null só se $default for null.
     */
    public static function float($name, $default = 0.0, $source = 'request')
    {
        try {
            $value = self::parseFloat(self::rawValue($name, $source));
        } catch (Throwable $error) {
            self::log(__METHOD__, $error);

            $value = null;
        }

        if ($value === null) {
            return $default === null ? null : (float) $default;
        }

        return $value;
    }

    /**
     * Valor decimal ou monetário digitado por pessoas: "1.234,56", "1,234.56", "10,5", "R$ 99,90".
     *
     * @param string $name Nome do campo.
     * @param float|null $default Valor padrão (0.0); null diferencia "não informado" de 0.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @return float|null null só se $default for null.
     *
     * @example $preco = InputHelper::decimal('preco');
     */
    public static function decimal($name, $default = 0.0, $source = 'request')
    {
        try {
            $value = self::parseDecimal(self::rawValue($name, $source));
        } catch (Throwable $error) {
            self::log(__METHOD__, $error);

            $value = null;
        }

        if ($value === null) {
            return $default === null ? null : (float) $default;
        }

        return $value;
    }

    /**
     * Booleano. Verdadeiro: 1, true, on, yes, y, sim, s. Falso: 0, false, off, no, n, nao, não, vazio. Outro valor devolve $default.
     *
     * @param string $name Nome do campo.
     * @param bool|null $default Valor padrão (false); null diferencia "não informado".
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @return bool|null null só se $default for null.
     */
    public static function bool($name, $default = false, $source = 'request')
    {
        try {
            $value = self::parseBool(self::rawValue($name, $source));
        } catch (Throwable $error) {
            self::log(__METHOD__, $error);

            $value = null;
        }

        if ($value === null) {
            return $default === null ? null : (bool) $default;
        }

        return $value;
    }

    /**
     * Comando: só letras, números, '.', '-' e '_' (filtro CMD do Joomla).
     *
     * @param string $name Nome do campo.
     * @param string $default Valor se o campo não vier ou for lista.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @return string
     */
    public static function cmd($name, $default = '', $source = 'request')
    {
        return self::filtered(__METHOD__, $name, $default, $source, 'cmd');
    }

    /**
     * Só letras e '_' (filtro WORD do Joomla).
     *
     * @param string $name Nome do campo.
     * @param string $default Valor se o campo não vier ou for lista.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @return string
     */
    public static function word($name, $default = '', $source = 'request')
    {
        return self::filtered(__METHOD__, $name, $default, $source, 'word');
    }

    /**
     * Só letras e números (filtro ALNUM do Joomla).
     *
     * @param string $name Nome do campo.
     * @param string $default Valor se o campo não vier ou for lista.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @return string
     */
    public static function alnum($name, $default = '', $source = 'request')
    {
        return self::filtered(__METHOD__, $name, $default, $source, 'alnum');
    }

    /**
     * Só caracteres válidos de Base64 (filtro BASE64 do Joomla).
     *
     * @param string $name Nome do campo.
     * @param string $default Valor se o campo não vier ou for lista.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @return string
     */
    public static function base64($name, $default = '', $source = 'request')
    {
        return self::filtered(__METHOD__, $name, $default, $source, 'base64');
    }

    /**
     * Valor que precisa estar numa lista permitida (status, ordenação, tipos).
     *
     * @param string $name Nome do campo.
     * @param array<int|string, mixed> $allowed Valores permitidos (comparados como texto).
     * @param mixed $default Valor se o campo não vier ou não estiver na lista.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @return mixed O item da lista (com o tipo dele) ou $default.
     *
     * @example InputHelper::oneOf('status', ['aberto', 'pago'], '');
     */
    public static function oneOf($name, array $allowed, $default = null, $source = 'request')
    {
        try {
            $value = self::rawValue($name, $source);

            if ($value === self::missing() || !is_scalar($value)) {
                return $default;
            }

            $value = trim((string) $value);

            foreach ($allowed as $option) {
                if ((string) $option === $value) {
                    return $option;
                }
            }

            return $default;
        } catch (Throwable $error) {
            self::log(__METHOD__, $error);

            return $default;
        }
    }

    /**
     * E-mail válido em minúsculas; formato inválido devolve $default.
     *
     * @param string $name Nome do campo.
     * @param string $default Valor se o campo não vier ou for inválido.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @return string
     */
    public static function email($name, $default = '', $source = 'request')
    {
        try {
            $email = self::string($name, '', $source);

            if ($email === '') {
                return (string) $default;
            }

            /*
             * Valida o que foi digitado, sem FILTER_SANITIZE_EMAIL: ele
             * remove caracteres e transformaria "ana silva@x.com" num
             * e-mail diferente, "anasilva@x.com", em vez de recusá-lo.
             */
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return (string) $default;
            }

            return strtolower($email);
        } catch (Throwable $error) {
            self::log(__METHOD__, $error);

            return (string) $default;
        }
    }

    /**
     * Nome de usuário filtrado (filtro USERNAME do Joomla).
     *
     * @param string $name Nome do campo.
     * @param string $default Valor se o campo não vier ou for lista.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @return string
     */
    public static function username($name, $default = '', $source = 'request')
    {
        return self::filtered(__METHOD__, $name, $default, $source, 'username');
    }

    /**
     * Caminho de arquivo filtrado (filtro PATH do Joomla).
     *
     * @param string $name Nome do campo.
     * @param string $default Valor se o campo não vier ou for lista.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @return string
     */
    public static function path($name, $default = '', $source = 'request')
    {
        return self::filtered(__METHOD__, $name, $default, $source, 'path');
    }

    /**
     * Lista/array enviado pelo formulário (campo[]=...), com objetos convertidos em arrays.
     *
     * @param string $name Nome do campo.
     * @param array<int|string, mixed> $default Valor se o campo não vier ou não for lista.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @return array<int|string, mixed>
     */
    public static function array($name, array $default = array(), $source = 'request')
    {
        try {
            $name = self::normalizeName($name);
            $sourceObject = self::resolveSource($name, $source);

            $value = $sourceObject->get($name, $default, 'array');

            if (!is_array($value)) {
                return $default;
            }

            return self::normalizeArray($value);
        } catch (Throwable $error) {
            self::log(__METHOD__, $error);

            return $default;
        }
    }

    /**
     * Lista de inteiros positivos; ignora o que não for numérico ou for menor ou igual a zero.
     *
     * @param string $name Nome do campo.
     * @param array<int|string, mixed> $default Valor se o campo não vier.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @param bool $unique Remove repetidos (padrão true).
     * @return int[]
     *
     * @example $ids = InputHelper::arrayOfInt('ids');
     */
    public static function arrayOfInt($name, array $default = array(), $source = 'request', $unique = true)
    {
        $values = self::array($name, $default, $source);
        $result = array();

        foreach ($values as $value) {
            if (!is_numeric($value)) {
                continue;
            }

            $value = (int) $value;

            if ($value <= 0) {
                continue;
            }

            $result[] = $value;
        }

        if ($unique) {
            $result = array_values(array_unique($result));
        }

        return $result;
    }

    /**
     * Lista de textos com trim; ignora itens vazios, listas e objetos.
     *
     * @param string $name Nome do campo.
     * @param array<int|string, mixed> $default Valor se o campo não vier.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @param bool $unique Remove repetidos (padrão true).
     * @return string[]
     */
    public static function arrayOfString($name, array $default = array(), $source = 'request', $unique = true)
    {
        $values = self::array($name, $default, $source);
        $result = array();

        foreach ($values as $value) {
            if (is_array($value) || is_object($value)) {
                continue;
            }

            $value = trim((string) $value);

            if ($value === '') {
                continue;
            }

            $result[] = $value;
        }

        if ($unique) {
            $result = array_values(array_unique($result));
        }

        return $result;
    }

    /**
     * Lê vários campos de uma vez, devolvendo todos (ausentes viram null).
     *
     * @param array<int|string, string|array<string, string>> $fields Mapa campo => filtro (ver value()), lista de nomes (filtro 'string') ou campo => mapa para sub-campos de um array.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @return array<string, mixed>
     *
     * @example InputHelper::only(['nome', 'idade' => 'int']);
     */
    public static function only(array $fields, $source = 'request')
    {
        $data = array();

        foreach ($fields as $field => $filter) {
            if (is_int($field)) {
                $field = $filter;
                $filter = 'string';
            }

            if (is_array($filter)) {
                $data[$field] = self::map(
                    array(
                        $field => $filter
                    ),
                    $source
                );

                $data[$field] = isset($data[$field][$field])
                    ? $data[$field][$field]
                    : array();

                continue;
            }

            $data[$field] = self::value(
                $field,
                null,
                $filter,
                $source
            );
        }

        return $data;
    }

    /**
     * Lê vários campos de uma vez, aplicando o filtro de cada um (getArray do Joomla). Mapa vazio devolve [].
     *
     * @param array<string, string|array<string, string>> $map Mapa campo => filtro ('string', 'int', 'uint', 'float', 'bool', 'word', 'alnum', 'cmd', 'base64', 'path', 'username', 'html', 'array', 'raw'), ou sub-mapa para campo array.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @return array<string, mixed> Vazio se a fonte não permitir leitura em lote.
     *
     * @example InputHelper::map(['nome' => 'string', 'id' => 'int']);
     */
    public static function map(array $map, $source = 'request')
    {
        /*
         * Com mapa vazio, o getArray() do Joomla devolve a requisição
         * inteira sem filtro nenhum.
         */
        if (empty($map)) {
            return array();
        }

        try {
            $sourceObject = self::source($source);

            if (!method_exists($sourceObject, 'getArray')) {
                throw new RuntimeException(
                    'A fonte informada não permite leitura em lote.'
                );
            }

            $data = $sourceObject->getArray($map);

            if (!is_array($data)) {
                return array();
            }

            // Campos ausentes no formulário são lidos do corpo JSON, se houver.
            if (self::sourceName($source) === 'request' && self::isJsonBody()) {
                $json = self::source('json');

                foreach ($map as $field => $filter) {
                    if (!self::existsIn($sourceObject, $field) && self::existsIn($json, $field)) {
                        $fromJson = $json->getArray(array($field => $filter));
                        $data[$field] = isset($fromJson[$field]) ? $fromJson[$field] : null;
                    }
                }
            }

            return self::normalizeArray($data);
        } catch (Throwable $error) {
            self::log(__METHOD__, $error);

            return array();
        }
    }

    /**
     * Atalho de map() lendo só o corpo do POST.
     *
     * @param array<string, string|array<string, string>> $map Mapa campo => filtro (ver map()).
     * @return array<string, mixed>
     *
     * @example $dados = InputHelper::post(['nome' => 'string', 'email' => 'string']);
     */
    public static function post(array $map)
    {
        return self::map($map, 'post');
    }

    /**
     * Atalho de map() lendo só a query string (GET).
     *
     * @param array<string, string|array<string, string>> $map Mapa campo => filtro (ver map()).
     * @return array<string, mixed>
     */
    public static function query(array $map)
    {
        return self::map($map, 'get');
    }

    /**
     * Atalho de map() lendo a requisição inteira (GET, POST e corpo JSON).
     *
     * @param array<string, string|array<string, string>> $map Mapa campo => filtro (ver map()).
     * @return array<string, mixed>
     */
    public static function request(array $map)
    {
        return self::map($map, 'request');
    }

    /**
     * Diz se o campo foi enviado (mesmo vazio ou 0).
     *
     * @param string $name Nome do campo.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @return bool
     */
    public static function has($name, $source = 'request')
    {
        try {
            $name = self::normalizeName($name);

            return self::existsIn(self::resolveSource($name, $source), $name);
        } catch (Throwable $error) {
            self::log(__METHOD__, $error);

            return false;
        }
    }

    /**
     * Diz se o método da requisição é POST.
     *
     * @return bool
     */
    public static function isPost()
    {
        try {
            return strtoupper(self::input()->getMethod()) === 'POST';
        } catch (Throwable $error) {
            self::log(__METHOD__, $error);

            return false;
        }
    }

    /**
     * Diz se o método da requisição é GET.
     *
     * @return bool
     */
    public static function isGet()
    {
        try {
            return strtoupper(self::input()->getMethod()) === 'GET';
        } catch (Throwable $error) {
            self::log(__METHOD__, $error);

            return false;
        }
    }

    /**
     * Método HTTP da requisição em maiúsculas ('GET', 'POST'...); '' em caso de falha.
     *
     * @return string
     */
    public static function method()
    {
        try {
            return strtoupper(self::input()->getMethod());
        } catch (Throwable $error) {
            self::log(__METHOD__, $error);

            return '';
        }
    }

    /**
     * Diz se a requisição é AJAX/JSON: X-Requested-With xmlhttprequest, format=json ou Accept com application/json.
     *
     * @return bool
     */
    public static function isAjax()
    {
        try {
            $requestedWith = self::server(
                'HTTP_X_REQUESTED_WITH',
                ''
            );

            if (strtolower($requestedWith) === 'xmlhttprequest') {
                return true;
            }

            $format = self::cmd('format', '', 'request');

            if (strtolower($format) === 'json') {
                return true;
            }

            $accept = self::server(
                'HTTP_ACCEPT',
                ''
            );

            return stripos($accept, 'application/json') !== false;
        } catch (Throwable $error) {
            self::log(__METHOD__, $error);

            return false;
        }
    }

    /**
     * Alias de isAjax().
     *
     * @return bool
     */
    public static function expectsJson()
    {
        return self::isAjax();
    }

    /**
     * Variável de servidor ($_SERVER) como texto.
     *
     * @param string $name Nome da variável. Ex.: 'HTTP_USER_AGENT'.
     * @param string $default Valor se não existir.
     * @return string
     */
    public static function server($name, $default = '')
    {
        try {
            return self::string($name, $default, 'server');
        } catch (Throwable $error) {
            self::log(__METHOD__, $error);

            return (string) $default;
        }
    }

    /**
     * IP do cliente (REMOTE_ADDR) se for válido; null se ausente ou inválido.
     *
     * @return string|null
     */
    public static function ip()
    {
        try {
            $ip = self::server('REMOTE_ADDR', '');

            if ($ip === '') {
                return null;
            }

            if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                return null;
            }

            return $ip;
        } catch (Throwable $error) {
            self::log(__METHOD__, $error);

            return null;
        }
    }

    /**
     * User-Agent do cliente ('' se ausente).
     *
     * @return string
     */
    public static function userAgent()
    {
        return self::server('HTTP_USER_AGENT', '');
    }

    /**
     * Cabeçalho Referer ('' se ausente).
     *
     * @return string
     */
    public static function referer()
    {
        return self::server('HTTP_REFERER', '');
    }

    /**
     * Upload de um arquivo ($_FILES). Campo sem arquivo enviado devolve $default.
     *
     * Por padrão um arquivo "inseguro" (ex.: ZIP com ".php" nos bytes) é descartado sem erro e devolve $default.
     *
     * @param string $name Nome do campo.
     * @param mixed $default Valor se não houver arquivo (padrão null).
     * @param bool $raw true pula a checagem de segurança do Joomla (isSafeFile). Use só se validar o arquivo depois (UploadMaster) e gravar com nome gerado.
     * @return array<string, mixed>|mixed Entrada do $_FILES (name, type, tmp_name, error, size) ou $default.
     */
    public static function file($name, $default = null, $raw = false)
    {
        try {
            $name = self::normalizeName($name);

            $file = self::source('files')->get(
                $name,
                $default,
                $raw ? 'raw' : 'array'
            );

            if (!is_array($file) || self::isEmptyUpload($file)) {
                return $default;
            }

            return $file;
        } catch (Throwable $error) {
            self::log(__METHOD__, $error);

            return $default;
        }
    }

    /**
     * Vários uploads do mesmo campo (name="arquivos[]") como lista de entradas; os campos sem arquivo são ignorados.
     *
     * @param string $name Nome do campo.
     * @param array<int, array<string, mixed>> $default Valor se nenhum arquivo foi enviado.
     * @param bool $raw Ver file(). Sem ele, um único arquivo "inseguro" descarta a lista toda.
     * @return array<int, array<string, mixed>> Lista de entradas do $_FILES, ou $default.
     */
    public static function files($name, array $default = array(), $raw = false)
    {
        try {
            $name = self::normalizeName($name);

            $files = self::source('files')->get(
                $name,
                $default,
                $raw ? 'raw' : 'array'
            );

            if (!is_array($files)) {
                return $default;
            }

            if (
                isset($files['name']) &&
                isset($files['tmp_name']) &&
                isset($files['error'])
            ) {
                $files = array($files);
            }

            $sent = array();

            foreach ($files as $file) {
                if (is_array($file) && !self::isEmptyUpload($file)) {
                    $sent[] = $file;
                }
            }

            return empty($sent) ? $default : $sent;
        } catch (Throwable $error) {
            self::log(__METHOD__, $error);

            return $default;
        }
    }

    /*
     * Um <input type="file"> enviado sem arquivo chega com
     * error = UPLOAD_ERR_NO_FILE.
     */
    private static function isEmptyUpload(array $file)
    {
        return isset($file['error']) && (int) $file['error'] === UPLOAD_ERR_NO_FILE;
    }

    /**
     * Corpo JSON da requisição (ou de um campo) decodificado como array.
     *
     * @param string|null $name Campo que contém o JSON; null lê o corpo bruto (php://input).
     * @param array<int|string, mixed> $default Valor se vazio, inválido ou se o JSON não for objeto/lista.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @return array<int|string, mixed>
     */
    public static function json($name = null, $default = array(), $source = 'request')
    {
        try {
            if ($name === null || trim((string) $name) === '') {
                $raw = file_get_contents('php://input');
            } else {
                $raw = self::raw($name, '', $source, false);
            }

            if ($raw === false || trim((string) $raw) === '') {
                return $default;
            }

            $decoded = json_decode($raw, true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                return $default;
            }

            return is_array($decoded)
                ? $decoded
                : $default;
        } catch (Throwable $error) {
            self::log(__METHOD__, $error);

            return $default;
        }
    }

    /**
     * Lê 'page' e 'limit' e calcula o offset, com limites seguros.
     *
     * @param int $defaultLimit Itens por página se 'limit' não vier (mínimo 1).
     * @param int $maxLimit Teto de 'limit' (nunca menor que $defaultLimit).
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @return array{page: int, limit: int, offset: int}
     *
     * @example ['page' => $p, 'limit' => $l, 'offset' => $o] = InputHelper::pagination(20, 100);
     */
    public static function pagination($defaultLimit = 20, $maxLimit = 100, $source = 'request')
    {
        $defaultLimit = max(1, (int) $defaultLimit);
        $maxLimit = max($defaultLimit, (int) $maxLimit);

        $page = self::uint('page', 1, $source);

        if ($page <= 0) {
            $page = 1;
        }

        $limit = self::uint('limit', $defaultLimit, $source);

        if ($limit <= 0) {
            $limit = $defaultLimit;
        }

        if ($limit > $maxLimit) {
            $limit = $maxLimit;
        }

        $offset = ($page - 1) * $limit;

        return array(
            'page' => $page,
            'limit' => $limit,
            'offset' => $offset
        );
    }

    /**
     * Lê 'sort' e 'direction' aceitando só campos permitidos.
     *
     * @param string[] $allowedFields Campos que podem ser ordenados (comparação estrita).
     * @param string $defaultField Campo usado se 'sort' não vier ou não for permitido.
     * @param string $defaultDirection 'ASC' (padrão) ou 'DESC'.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @return array{field: string, direction: string} direction é 'ASC' ou 'DESC'.
     */
    public static function sorting(array $allowedFields, $defaultField, $defaultDirection = 'ASC', $source = 'request')
    {
        $defaultField = trim((string) $defaultField);
        $defaultDirection = strtoupper(
            trim((string) $defaultDirection)
        );

        if (!in_array($defaultDirection, array('ASC', 'DESC'), true)) {
            $defaultDirection = 'ASC';
        }

        $field = self::cmd(
            'sort',
            $defaultField,
            $source
        );

        if (!in_array($field, $allowedFields, true)) {
            $field = $defaultField;
        }

        $direction = strtoupper(
            self::cmd(
                'direction',
                $defaultDirection,
                $source
            )
        );

        if (!in_array($direction, array('ASC', 'DESC'), true)) {
            $direction = $defaultDirection;
        }

        return array(
            'field' => $field,
            'direction' => $direction
        );
    }

    /**
     * Lê filtros de listagem (como map()) e, por padrão, remove os vazios (null, '' e listas vazias).
     *
     * @param array<string, string|array<string, string>> $map Mapa campo => filtro (ver map()).
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @param bool $removeEmpty Remove filtros vazios (padrão true); 0 e false são mantidos.
     * @return array<string, mixed>
     *
     * @example InputHelper::filters(['status' => 'cmd', 'busca' => 'string']);
     */
    public static function filters(array $map, $source = 'request', $removeEmpty = true)
    {
        $filters = self::map($map, $source);

        if (!$removeEmpty) {
            return $filters;
        }

        foreach ($filters as $key => $value) {
            if (is_array($value)) {
                if (empty($value)) {
                    unset($filters[$key]);
                }

                continue;
            }

            if ($value === null || $value === '') {
                unset($filters[$key]);
            }
        }

        return $filters;
    }

    /**
     * CPF só com dígitos (remove máscara). Não valida os dígitos verificadores.
     *
     * @param string $name Nome do campo.
     * @param string $default Valor se vazio.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @return string
     */
    public static function cpf($name, $default = '', $source = 'request')
    {
        $cpf = self::string($name, '', $source);

        if ($cpf === '') {
            return $default;
        }

        $cpf = preg_replace('/\D+/', '', $cpf);

        return $cpf === '' ? $default : $cpf;
    }

    /**
     * CNPJ só com dígitos (remove máscara). Não valida os dígitos verificadores.
     *
     * @param string $name Nome do campo.
     * @param string $default Valor se vazio.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @return string
     */
    public static function cnpj($name, $default = '', $source = 'request')
    {
        $cnpj = self::string($name, '', $source);

        if ($cnpj === '') {
            return $default;
        }

        $cnpj = preg_replace('/\D+/', '', $cnpj);

        return $cnpj === '' ? $default : $cnpj;
    }

    /**
     * Telefone só com dígitos (remove máscara).
     *
     * @param string $name Nome do campo.
     * @param string $default Valor se vazio.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @return string
     */
    public static function phone($name, $default = '', $source = 'request')
    {
        $phone = self::string($name, '', $source);

        if ($phone === '') {
            return $default;
        }

        $phone = preg_replace('/\D+/', '', $phone);

        return $phone === '' ? $default : $phone;
    }

    /**
     * Data no formato AAAA-MM-DD; formato ou data inválida devolve $default.
     *
     * @param string $name Nome do campo.
     * @param string $default Valor se vazio ou inválida.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @return string
     */
    public static function date($name, $default = '', $source = 'request')
    {
        $date = self::string($name, '', $source);

        if ($date === '') {
            return $default;
        }

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return $default;
        }

        $dateTime = DateTime::createFromFormat(
            'Y-m-d',
            $date
        );

        if (!$dateTime || $dateTime->format('Y-m-d') !== $date) {
            return $default;
        }

        return $date;
    }

    /**
     * Data digitada como DD/MM/AAAA, devolvida no formato AAAA-MM-DD; inválida devolve $default.
     *
     * @param string $name Nome do campo.
     * @param string $default Valor se vazio ou inválida.
     * @param string $source Fonte: 'request' (padrão; cai no corpo JSON se o campo não veio), 'get', 'post', 'files', 'server', 'cookie' ou 'json'.
     * @return string
     */
    public static function dateBr($name, $default = '', $source = 'request')
    {
        $date = self::string($name, '', $source);

        if ($date === '') {
            return $default;
        }

        if (!preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $date)) {
            return $default;
        }

        $dateTime = DateTime::createFromFormat(
            'd/m/Y',
            $date
        );

        if (!$dateTime || $dateTime->format('d/m/Y') !== $date) {
            return $default;
        }

        return $dateTime->format('Y-m-d');
    }
}