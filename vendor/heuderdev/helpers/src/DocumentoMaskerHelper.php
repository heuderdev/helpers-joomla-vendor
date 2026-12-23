<?php

// Bloqueia só o acesso direto pela URL; carrega no Joomla, Laravel ou PHP puro.
if (!defined('_JEXEC') && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    die('Acesso restrito.');
}

/**
 * Exceção lançada com $lancarExcecao = true quando o documento é inválido.
 * A mensagem é a do tipo (CPF/CNPJ); o documento não vai junto, para não vazar dado pessoal.
 */
class DocumentoMaskerHelperException extends InvalidArgumentException
{
}

/**
 * Valida e mascara CPF e CNPJ, inclusive o CNPJ alfanumérico (Receita
 * Federal, a partir de 2026). Serve para exibir documentos em telas,
 * e-mails, logs e exportações sem expor o número inteiro (LGPD).
 *
 *   DocumentoMaskerHelper::mascarar('123.456.789-09');     // '123.***.***-09'
 *   DocumentoMaskerHelper::mascarar('11.222.333/0001-81'); // '11.2**.***\/****-81'
 *   DocumentoMaskerHelper::mascarar('12ABC34501DE35');     // '12.A**.***\/****-35'
 *   DocumentoMaskerHelper::mascarar('111');                // 'CPF-INVÁLIDO'
 *   DocumentoMaskerHelper::validar('11.222.333/0001-81');  // true (CPF ou CNPJ)
 *   DocumentoMaskerHelper::validarCPF('529.982.247-25');   // true
 *   DocumentoMaskerHelper::validarCNPJ('12.ABC.345/01DE-35'); // true
 *   DocumentoMaskerHelper::tipo('11222333000181');         // 'cnpj'
 *
 *   // Gravar no banco: só o documento válido, sem pontuação (null se inválido)
 *   DocumentoMaskerHelper::paraBanco('529.982.247-25');    // '52998224725'
 *   DocumentoMaskerHelper::paraBanco('12.abc.345/01de-35'); // '12ABC34501DE35'
 *
 *   // Mostrar completo no front-end
 *   DocumentoMaskerHelper::formatar('52998224725');        // '529.982.247-25'
 *   DocumentoMaskerHelper::formatar('12ABC34501DE35');     // '12.ABC.345\/01DE-35'
 *
 * mascarar() e formatar(): documento inválido volta como a mensagem de erro,
 * por padrão as constantes CPF_INVALIDO e CNPJ_INVALIDO. paraBanco():
 * inválido volta null, para nunca gravar a mensagem de erro numa coluna.
 *
 * Trocar as mensagens:
 *   // numa chamada: texto (vale para CPF e CNPJ) ou array por tipo
 *   DocumentoMaskerHelper::mascarar('123', false, 'Documento inválido');
 *   DocumentoMaskerHelper::formatar('123', false, array('cpf' => 'CPF incorreto'));
 *   // para o processo todo (bootstrap); resetMensagens() volta ao padrão
 *   DocumentoMaskerHelper::setMensagens(array('cpf' => 'CPF incorreto', 'cnpj' => 'CNPJ incorreto'));
 *
 * Zeros à esquerda (desligado por padrão): documento que veio de coluna
 * numérica ou do Excel perde os zeros do começo. Com $completarZeros = true
 * (ou setCompletarZeros(true) para o processo todo), entrada só de dígitos
 * recebe zeros à esquerda: 8-10 posições até 11 (CPF) e 12-13 até 14
 * (CNPJ), e então é validada normalmente. Com 14 nada é completado. Com 11
 * vale o CPF; só se o CPF for inválido, testa como CNPJ com '000' na frente.
 * Se nada passar, é inválido.
 *   DocumentoMaskerHelper::paraBanco('4235678965', false, null, true); // '04235678965'
 *   DocumentoMaskerHelper::validar('4235678965', true);                // true
 *
 * Com $lancarExcecao = true, lança DocumentoMaskerHelperException (filha de
 * InvalidArgumentException), com a mesma mensagem. Ela não traz o documento,
 * para não vazar dado pessoal em log.
 *
 * Nomes de método no PHP não diferenciam maiúsculas: validarCPF() e
 * validarCpf() são o mesmo método, e as duas formas funcionam.
 *
 * Diferença para o ValidationHelper: as regras 'cpf' e 'cnpj' de lá aceitam
 * só dígitos; este helper aceita também o CNPJ alfanumérico e mascara.
 *
 * null vira texto vazio (inválido). Valor que não é escalar lança TypeError.
 *
 * @see docs/documento-masker-helper.html
 */
final class DocumentoMaskerHelper
{
    const CPF_INVALIDO = 'CPF-INVÁLIDO';

    const CNPJ_INVALIDO = 'CNPJ-INVÁLIDO';

    const TIPO_CPF = 'cpf';

    const TIPO_CNPJ = 'cnpj';

    // Pesos do Módulo 11 do CNPJ (1º e 2º dígito verificador).
    private static $pesosCnpjDv1 = array(5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2);

    private static $pesosCnpjDv2 = array(6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2);

    // Completar zeros à esquerda quando a chamada não disser (setCompletarZeros()).
    private static $completarZerosPadrao = false;

    // Mensagens de documento inválido em uso (setMensagens() troca para todo o processo).
    private static $mensagens = array(
        self::TIPO_CPF => self::CPF_INVALIDO,
        self::TIPO_CNPJ => self::CNPJ_INVALIDO
    );

    // ------------------------------------------------------------------
    // API pública
    // ------------------------------------------------------------------

    /**
     * Valida e mascara CPF ou CNPJ (numérico ou alfanumérico): '123.***.***-09'.
     *
     * Inválido: devolve a mensagem de erro (padrão CPF_INVALIDO / CNPJ_INVALIDO;
     * troque com $mensagens ou setMensagens()) ou lança exceção.
     *
     * @param mixed $documento CPF ou CNPJ, com ou sem pontuação (null vira vazio, que é inválido).
     * @param bool $lancarExcecao true lança DocumentoMaskerHelperException em vez de devolver a mensagem.
     * @param string|array<string, string>|null $mensagens Mensagem de erro: texto (vale para CPF e CNPJ) ou array('cpf' => ..., 'cnpj' => ...).
     * @param bool|null $completarZeros null = usa setCompletarZeros(); true/false vale só nesta chamada.
     * @return string Documento mascarado, ou a mensagem de erro.
     * @throws DocumentoMaskerHelperException Se inválido e $lancarExcecao for true.
     * @throws TypeError Se $documento não for escalar/null ou $mensagens/$completarZeros tiverem tipo errado.
     *
     * @example DocumentoMaskerHelper::mascarar('123.456.789-09'); // '123.***.***-09'
     */
    public static function mascarar($documento, $lancarExcecao = false, $mensagens = null, $completarZeros = null)
    {
        list($cpf, $cnpj) = self::preparar($documento, $completarZeros);

        if (self::cpfValido($cpf)) {
            return self::formatarMascaraCpf($cpf);
        }

        if (self::cnpjValido($cnpj)) {
            return self::formatarMascaraCnpj($cnpj);
        }

        return self::falhar(self::identificarErro($cpf), $lancarExcecao, $mensagens);
    }

    /**
     * Mascara só CPF, no formato 123.***.***-09.
     *
     * @param mixed $cpf CPF com ou sem pontuação.
     * @param bool $lancarExcecao true lança DocumentoMaskerHelperException em vez de devolver a mensagem.
     * @param string|array<string, string>|null $mensagens Mensagem de erro: texto (vale para CPF e CNPJ) ou array('cpf' => ..., 'cnpj' => ...).
     * @param bool|null $completarZeros null = usa setCompletarZeros(); true/false vale só nesta chamada.
     * @return string CPF mascarado, ou a mensagem de erro.
     * @throws DocumentoMaskerHelperException Se inválido e $lancarExcecao for true.
     */
    public static function mascararCpf($cpf, $lancarExcecao = false, $mensagens = null, $completarZeros = null)
    {
        list($limpo) = self::preparar($cpf, $completarZeros);

        if (!self::cpfValido($limpo)) {
            return self::falhar(self::TIPO_CPF, $lancarExcecao, $mensagens);
        }

        return self::formatarMascaraCpf($limpo);
    }

    /**
     * Mascara só CNPJ (numérico ou alfanumérico), no formato 12.3**.***\/****-90.
     *
     * @param mixed $cnpj CNPJ com ou sem pontuação.
     * @param bool $lancarExcecao true lança DocumentoMaskerHelperException em vez de devolver a mensagem.
     * @param string|array<string, string>|null $mensagens Mensagem de erro: texto (vale para CPF e CNPJ) ou array('cpf' => ..., 'cnpj' => ...).
     * @param bool|null $completarZeros null = usa setCompletarZeros(); true/false vale só nesta chamada.
     * @return string CNPJ mascarado, ou a mensagem de erro.
     * @throws DocumentoMaskerHelperException Se inválido e $lancarExcecao for true.
     */
    public static function mascararCnpj($cnpj, $lancarExcecao = false, $mensagens = null, $completarZeros = null)
    {
        list(, $limpo) = self::preparar($cnpj, $completarZeros);

        if (!self::cnpjValido($limpo)) {
            return self::falhar(self::TIPO_CNPJ, $lancarExcecao, $mensagens);
        }

        return self::formatarMascaraCnpj($limpo);
    }

    /**
     * true se for CPF ou CNPJ (numérico ou alfanumérico) válido.
     *
     * @param mixed $documento CPF ou CNPJ, com ou sem pontuação.
     * @param bool|null $completarZeros null = usa setCompletarZeros(); true/false vale só nesta chamada.
     * @return bool
     *
     * @example DocumentoMaskerHelper::validar('11.222.333/0001-81'); // true
     */
    public static function validar($documento, $completarZeros = null)
    {
        list($cpf, $cnpj) = self::preparar($documento, $completarZeros);

        return self::cpfValido($cpf) || self::cnpjValido($cnpj);
    }

    /**
     * Valida CPF pelo Módulo 11 oficial. Aceita com ou sem pontuação.
     *
     * validarCpf() também funciona (nome de método não diferencia maiúsculas).
     *
     * @param mixed $cpf CPF com ou sem pontuação.
     * @param bool|null $completarZeros null = usa setCompletarZeros(); true/false vale só nesta chamada.
     * @return bool
     */
    public static function validarCPF($cpf, $completarZeros = null)
    {
        list($limpo) = self::preparar($cpf, $completarZeros);

        return self::cpfValido($limpo);
    }

    /**
     * Valida CNPJ numérico (antigo) ou alfanumérico (novo), Módulo 11 com ASCII - 48.
     *
     * validarCnpj() também funciona.
     *
     * @param mixed $cnpj CNPJ com ou sem pontuação.
     * @param bool|null $completarZeros null = usa setCompletarZeros(); true/false vale só nesta chamada.
     * @return bool
     */
    public static function validarCNPJ($cnpj, $completarZeros = null)
    {
        list(, $limpo) = self::preparar($cnpj, $completarZeros);

        return self::cnpjValido($limpo);
    }

    /**
     * Documento válido sem pontuação e em maiúsculas, pronto para gravar numa coluna VARCHAR(14).
     *
     * '529.982.247-25' => '52998224725'; '12.abc.345/01de-35' => '12ABC34501DE35'.
     * Inválido: null (nunca a mensagem de erro), ou exceção com $lancarExcecao.
     * Com $completarZeros devolve já com os zeros: '4235678965' => '04235678965'.
     *
     * @param mixed $documento CPF ou CNPJ, com ou sem pontuação.
     * @param bool $lancarExcecao true lança DocumentoMaskerHelperException se inválido.
     * @param string|array<string, string>|null $mensagens Mensagem de erro: texto (vale para CPF e CNPJ) ou array('cpf' => ..., 'cnpj' => ...). Usada só na exceção.
     * @param bool|null $completarZeros null = usa setCompletarZeros(); true/false vale só nesta chamada.
     * @return string|null Documento limpo, ou null se inválido.
     * @throws DocumentoMaskerHelperException Se inválido e $lancarExcecao for true.
     *
     * @example DocumentoMaskerHelper::paraBanco('529.982.247-25'); // '52998224725'
     */
    public static function paraBanco($documento, $lancarExcecao = false, $mensagens = null, $completarZeros = null)
    {
        list($cpf, $cnpj) = self::preparar($documento, $completarZeros);

        if (self::cpfValido($cpf)) {
            return $cpf;
        }

        if (self::cnpjValido($cnpj)) {
            return $cnpj;
        }

        if ($lancarExcecao) {
            self::falhar(self::identificarErro($cpf), true, $mensagens);
        }

        return null;
    }

    /**
     * Documento completo com a máscara, para exibir.
     *
     * CPF 529.982.247-25, CNPJ 11.222.333/0001-81 ou 12.ABC.345/01DE-35.
     * Inválido: mensagem de erro (como em mascarar()) ou exceção.
     *
     * @param mixed $documento CPF ou CNPJ, com ou sem pontuação.
     * @param bool $lancarExcecao true lança DocumentoMaskerHelperException em vez de devolver a mensagem.
     * @param string|array<string, string>|null $mensagens Mensagem de erro: texto (vale para CPF e CNPJ) ou array('cpf' => ..., 'cnpj' => ...).
     * @param bool|null $completarZeros null = usa setCompletarZeros(); true/false vale só nesta chamada.
     * @return string Documento formatado, ou a mensagem de erro.
     * @throws DocumentoMaskerHelperException Se inválido e $lancarExcecao for true.
     */
    public static function formatar($documento, $lancarExcecao = false, $mensagens = null, $completarZeros = null)
    {
        list($cpf, $cnpj) = self::preparar($documento, $completarZeros);

        if (self::cpfValido($cpf)) {
            return self::formatarCompletoCpf($cpf);
        }

        if (self::cnpjValido($cnpj)) {
            return self::formatarCompletoCnpj($cnpj);
        }

        return self::falhar(self::identificarErro($cpf), $lancarExcecao, $mensagens);
    }

    /**
     * Só CPF completo: 529.982.247-25.
     *
     * @param mixed $cpf CPF com ou sem pontuação.
     * @param bool $lancarExcecao true lança DocumentoMaskerHelperException em vez de devolver a mensagem.
     * @param string|array<string, string>|null $mensagens Mensagem de erro: texto (vale para CPF e CNPJ) ou array('cpf' => ..., 'cnpj' => ...).
     * @param bool|null $completarZeros null = usa setCompletarZeros(); true/false vale só nesta chamada.
     * @return string CPF formatado, ou a mensagem de erro.
     * @throws DocumentoMaskerHelperException Se inválido e $lancarExcecao for true.
     */
    public static function formatarCpf($cpf, $lancarExcecao = false, $mensagens = null, $completarZeros = null)
    {
        list($limpo) = self::preparar($cpf, $completarZeros);

        if (!self::cpfValido($limpo)) {
            return self::falhar(self::TIPO_CPF, $lancarExcecao, $mensagens);
        }

        return self::formatarCompletoCpf($limpo);
    }

    /**
     * Só CNPJ completo (numérico ou alfanumérico): 11.222.333/0001-81.
     *
     * @param mixed $cnpj CNPJ com ou sem pontuação.
     * @param bool $lancarExcecao true lança DocumentoMaskerHelperException em vez de devolver a mensagem.
     * @param string|array<string, string>|null $mensagens Mensagem de erro: texto (vale para CPF e CNPJ) ou array('cpf' => ..., 'cnpj' => ...).
     * @param bool|null $completarZeros null = usa setCompletarZeros(); true/false vale só nesta chamada.
     * @return string CNPJ formatado, ou a mensagem de erro.
     * @throws DocumentoMaskerHelperException Se inválido e $lancarExcecao for true.
     */
    public static function formatarCnpj($cnpj, $lancarExcecao = false, $mensagens = null, $completarZeros = null)
    {
        list(, $limpo) = self::preparar($cnpj, $completarZeros);

        if (!self::cnpjValido($limpo)) {
            return self::falhar(self::TIPO_CNPJ, $lancarExcecao, $mensagens);
        }

        return self::formatarCompletoCnpj($limpo);
    }

    /**
     * Tipo do documento: 'cpf', 'cnpj' ou null quando não é válido.
     *
     * @param mixed $documento CPF ou CNPJ, com ou sem pontuação.
     * @param bool|null $completarZeros null = usa setCompletarZeros(); true/false vale só nesta chamada.
     * @return string|null 'cpf', 'cnpj' ou null.
     *
     * @example DocumentoMaskerHelper::tipo('11222333000181'); // 'cnpj'
     */
    public static function tipo($documento, $completarZeros = null)
    {
        list($cpf, $cnpj) = self::preparar($documento, $completarZeros);

        if (self::cpfValido($cpf)) {
            return self::TIPO_CPF;
        }

        if (self::cnpjValido($cnpj)) {
            return self::TIPO_CNPJ;
        }

        return null;
    }

    /**
     * Documento sem pontuação e em maiúsculas: '12.abc.345/01de-35' => '12ABC34501DE35'.
     *
     * Não valida: para gravar no banco, prefira paraBanco().
     *
     * @param mixed $documento Texto, número ou null (null vira '').
     * @return string
     * @throws TypeError Se $documento não for escalar nem null.
     */
    public static function limpar($documento)
    {
        $texto = strtoupper(trim(self::texto($documento)));
        $limpo = preg_replace('/[^A-Z0-9]/', '', $texto);

        return $limpo === null ? '' : $limpo;
    }

    // ------------------------------------------------------------------
    // Zeros à esquerda
    // ------------------------------------------------------------------

    /**
     * Liga ou desliga, para o processo todo, o preenchimento de zeros à esquerda (padrão: desligado).
     *
     * O parâmetro $completarZeros de cada método, quando true ou false, vale mais que esta configuração.
     *
     * @param bool $ativo true liga, false desliga.
     * @return void
     * @throws TypeError Se $ativo não for bool.
     */
    public static function setCompletarZeros($ativo)
    {
        if (!is_bool($ativo)) {
            throw new TypeError('DocumentoMaskerHelper: setCompletarZeros() espera true ou false; recebido ' . gettype($ativo) . '.');
        }

        self::$completarZerosPadrao = $ativo;
    }

    /**
     * true se o preenchimento de zeros estiver ligado para o processo.
     *
     * @return bool
     */
    public static function completarZerosAtivo()
    {
        return self::$completarZerosPadrao;
    }

    // ------------------------------------------------------------------
    // Mensagens de erro
    // ------------------------------------------------------------------

    /**
     * Troca as mensagens padrão de documento inválido para o processo todo (ex.: no bootstrap do componente).
     *
     * Aceita as mesmas formas do parâmetro $mensagens: texto (as duas) ou array('cpf' => ..., 'cnpj' => ...).
     * A chave que não vier continua como está.
     *
     * @param string|array<string, string> $mensagens Texto único ou array com as chaves 'cpf' e/ou 'cnpj'.
     * @return void
     * @throws InvalidArgumentException Se o array tiver chave diferente de 'cpf'/'cnpj'.
     * @throws TypeError Se o tipo de $mensagens ou de algum valor for inválido.
     */
    public static function setMensagens($mensagens)
    {
        foreach (self::normalizarMensagens($mensagens) as $tipo => $texto) {
            self::$mensagens[$tipo] = $texto;
        }
    }

    /**
     * Volta às constantes CPF_INVALIDO e CNPJ_INVALIDO.
     *
     * @return void
     */
    public static function resetMensagens()
    {
        self::$mensagens = array(
            self::TIPO_CPF => self::CPF_INVALIDO,
            self::TIPO_CNPJ => self::CNPJ_INVALIDO
        );
    }

    /**
     * Mensagens de erro em uso.
     *
     * @return array{cpf: string, cnpj: string}
     */
    public static function mensagens()
    {
        return self::$mensagens;
    }

    // ------------------------------------------------------------------
    // Internos (recebem o documento já limpo)
    // ------------------------------------------------------------------

    /*
     * Devolve array(candidato a CPF, candidato a CNPJ), já limpos. Sem a opção,
     * os dois são o próprio limpar(). Com a opção, entrada só de dígitos:
     * 8-10 => CPF de 11 (até '000'); 12-13 => CNPJ de 14 (até '00');
     * 14 => como está; 11 => CPF como está e, só se o CPF for inválido,
     * CNPJ com '000' na frente.
     */
    private static function preparar($documento, $completarZeros)
    {
        $limpo = self::limpar($documento);

        if ($completarZeros === null) {
            $completarZeros = self::$completarZerosPadrao;
        } elseif (!is_bool($completarZeros)) {
            throw new TypeError('DocumentoMaskerHelper: $completarZeros deve ser true, false ou null; recebido ' . gettype($completarZeros) . '.');
        }

        $tamanho = strlen($limpo);

        // Tamanho de CNPJ (14): valida como está.
        if (!$completarZeros || !ctype_digit($limpo) || $tamanho === 14) {
            return array($limpo, $limpo);
        }

        // Tamanho de CPF (11): o CPF vale como está. Só se ele for inválido,
        // reteste como CNPJ que perdeu '000'. Um CPF válido nunca vira CNPJ.
        if ($tamanho === 11) {
            return array($limpo, self::cpfValido($limpo) ? $limpo : '000' . $limpo);
        }

        return array(self::completarZeros($limpo, 11), self::completarZeros($limpo, 14));
    }

    /*
     * Completa com '0', '00' ou '000' à esquerda até $tamanho; fora dessa
     * faixa devolve como veio.
     */
    private static function completarZeros($digitos, $tamanho)
    {
        $faltam = $tamanho - strlen($digitos);

        if ($faltam < 1 || $faltam > 3) {
            return $digitos;
        }

        return str_repeat('0', $faltam) . $digitos;
    }

    private static function cpfValido($limpo)
    {
        if (strlen($limpo) !== 11 || !ctype_digit($limpo)) {
            return false;
        }

        if (preg_match('/^(\d)\1{10}$/', $limpo) === 1) {
            return false;
        }

        for ($t = 9; $t < 11; $t++) {
            $soma = 0;

            for ($i = 0; $i < $t; $i++) {
                $soma += ((int) $limpo[$i]) * (($t + 1) - $i);
            }

            $resto = $soma % 11;
            $digito = ($resto < 2) ? 0 : 11 - $resto;

            if ((int) $limpo[$t] !== $digito) {
                return false;
            }
        }

        return true;
    }

    private static function cnpjValido($limpo)
    {
        // 12 posições alfanuméricas + 2 dígitos verificadores numéricos.
        if (strlen($limpo) !== 14 || preg_match('/^[A-Z0-9]{12}\d{2}$/', $limpo) !== 1) {
            return false;
        }

        if (preg_match('/^([A-Z0-9])\1{13}$/', $limpo) === 1) {
            return false;
        }

        $base = substr($limpo, 0, 12);
        $dv1 = self::calcularDigitoCnpj($base, self::$pesosCnpjDv1);
        $dv2 = self::calcularDigitoCnpj($base . $dv1, self::$pesosCnpjDv2);

        return ((int) $limpo[12] === $dv1) && ((int) $limpo[13] === $dv2);
    }

    /*
     * Valor de cada posição = código ASCII - 48 ('0'..'9' => 0..9, 'A' => 17 ...).
     */
    private static function calcularDigitoCnpj($base, array $pesos)
    {
        $soma = 0;

        foreach ($pesos as $i => $peso) {
            $soma += (ord($base[$i]) - 48) * $peso;
        }

        $resto = $soma % 11;

        return ($resto < 2) ? 0 : 11 - $resto;
    }

    /*
     * Só dígitos com até 11 posições (ou vazio) é tentativa de CPF;
     * o resto (mais longo ou com letras) é tentativa de CNPJ.
     */
    private static function identificarErro($limpo)
    {
        if ($limpo === '' || (ctype_digit($limpo) && strlen($limpo) <= 11)) {
            return self::TIPO_CPF;
        }

        return self::TIPO_CNPJ;
    }

    /*
     * Devolve (ou lança) a mensagem de erro do tipo ('cpf' ou 'cnpj').
     */
    private static function falhar($tipo, $lancarExcecao, $mensagens)
    {
        $erro = self::mensagemErro($tipo, $mensagens);

        if ($lancarExcecao) {
            throw new DocumentoMaskerHelperException($erro);
        }

        return $erro;
    }

    /*
     * Ordem: mensagem da chamada > setMensagens() > constante.
     * $mensagens: null, texto (vale para CPF e CNPJ) ou
     * array('cpf' => '...', 'cnpj' => '...'), com uma ou as duas chaves.
     */
    private static function mensagemErro($tipo, $mensagens)
    {
        $daChamada = self::normalizarMensagens($mensagens);

        if (isset($daChamada[$tipo])) {
            return $daChamada[$tipo];
        }

        return self::$mensagens[$tipo];
    }

    private static function normalizarMensagens($mensagens)
    {
        if ($mensagens === null) {
            return array();
        }

        if (is_string($mensagens)) {
            return array(self::TIPO_CPF => $mensagens, self::TIPO_CNPJ => $mensagens);
        }

        if (!is_array($mensagens)) {
            throw new TypeError('DocumentoMaskerHelper: mensagens devem ser texto, array ou null; recebido ' . gettype($mensagens) . '.');
        }

        $saida = array();

        foreach ($mensagens as $chave => $texto) {
            $chave = strtolower((string) $chave);

            if ($chave !== self::TIPO_CPF && $chave !== self::TIPO_CNPJ) {
                throw new InvalidArgumentException("DocumentoMaskerHelper: chave de mensagem desconhecida '{$chave}'. Use 'cpf' ou 'cnpj'.");
            }

            if (!is_string($texto)) {
                throw new TypeError("DocumentoMaskerHelper: a mensagem '{$chave}' deve ser texto.");
            }

            $saida[$chave] = $texto;
        }

        return $saida;
    }

    private static function formatarMascaraCpf($limpo)
    {
        return sprintf('%s.***.***-%s', substr($limpo, 0, 3), substr($limpo, -2));
    }

    private static function formatarMascaraCnpj($limpo)
    {
        return sprintf(
            '%s.%s**.***/****-%s',
            substr($limpo, 0, 2),
            substr($limpo, 2, 1),
            substr($limpo, -2)
        );
    }

    private static function formatarCompletoCpf($limpo)
    {
        return substr($limpo, 0, 3) . '.' . substr($limpo, 3, 3) . '.' . substr($limpo, 6, 3) . '-' . substr($limpo, 9, 2);
    }

    private static function formatarCompletoCnpj($limpo)
    {
        return substr($limpo, 0, 2) . '.' . substr($limpo, 2, 3) . '.' . substr($limpo, 5, 3) . '/' . substr($limpo, 8, 4) . '-' . substr($limpo, 12, 2);
    }

    /*
     * null => ''; escalar => string; outro tipo => TypeError.
     */
    private static function texto($valor)
    {
        if ($valor === null) {
            return '';
        }

        if (!is_scalar($valor)) {
            throw new TypeError('DocumentoMaskerHelper: documento deve ser texto, número ou null; recebido ' . gettype($valor) . '.');
        }

        return (string) $valor;
    }
}
