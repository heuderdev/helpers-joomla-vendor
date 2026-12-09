<?php

// Bloqueia só o acesso direto pela URL; carrega no Joomla, Laravel ou PHP puro.
if (!defined('_JEXEC') && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    die('Acesso restrito.');
}

/*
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
 * mascarar() e formatar(): documento inválido volta como a constante
 * CPF_INVALIDO ou CNPJ_INVALIDO. paraBanco(): inválido volta null, para
 * nunca gravar a constante de erro numa coluna.
 * Com $lancarExcecao = true, lança DocumentoMaskerHelperException (filha de
 * InvalidArgumentException). A mensagem da exceção não traz o documento,
 * para não vazar dado pessoal em log.
 *
 * Nomes de método no PHP não diferenciam maiúsculas: validarCPF() e
 * validarCpf() são o mesmo método, e as duas formas funcionam.
 *
 * Diferença para o ValidationHelper: as regras 'cpf' e 'cnpj' de lá aceitam
 * só dígitos; este helper aceita também o CNPJ alfanumérico e mascara.
 *
 * null vira texto vazio (inválido). Valor que não é escalar lança TypeError.
 */

class DocumentoMaskerHelperException extends InvalidArgumentException
{
}

final class DocumentoMaskerHelper
{
    const CPF_INVALIDO = 'CPF-INVÁLIDO';

    const CNPJ_INVALIDO = 'CNPJ-INVÁLIDO';

    const TIPO_CPF = 'cpf';

    const TIPO_CNPJ = 'cnpj';

    // Pesos do Módulo 11 do CNPJ (1º e 2º dígito verificador).
    private static $pesosCnpjDv1 = array(5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2);

    private static $pesosCnpjDv2 = array(6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2);

    // ------------------------------------------------------------------
    // API pública
    // ------------------------------------------------------------------

    /*
     * Valida e mascara CPF ou CNPJ (numérico ou alfanumérico).
     * Inválido: devolve CPF_INVALIDO / CNPJ_INVALIDO ou lança exceção.
     */
    public static function mascarar($documento, $lancarExcecao = false)
    {
        $limpo = self::limpar($documento);

        if (self::cpfValido($limpo)) {
            return self::formatarMascaraCpf($limpo);
        }

        if (self::cnpjValido($limpo)) {
            return self::formatarMascaraCnpj($limpo);
        }

        return self::falhar(self::identificarErro($limpo), $lancarExcecao);
    }

    /*
     * Mascara só CPF, no formato 123.***.***-09.
     */
    public static function mascararCpf($cpf, $lancarExcecao = false)
    {
        $limpo = self::limpar($cpf);

        if (!self::cpfValido($limpo)) {
            return self::falhar(self::CPF_INVALIDO, $lancarExcecao);
        }

        return self::formatarMascaraCpf($limpo);
    }

    /*
     * Mascara só CNPJ (numérico ou alfanumérico), no formato 12.3**.***\/****-90.
     */
    public static function mascararCnpj($cnpj, $lancarExcecao = false)
    {
        $limpo = self::limpar($cnpj);

        if (!self::cnpjValido($limpo)) {
            return self::falhar(self::CNPJ_INVALIDO, $lancarExcecao);
        }

        return self::formatarMascaraCnpj($limpo);
    }

    /*
     * true se for CPF ou CNPJ (numérico ou alfanumérico) válido.
     */
    public static function validar($documento)
    {
        $limpo = self::limpar($documento);

        return self::cpfValido($limpo) || self::cnpjValido($limpo);
    }

    /*
     * CPF pelo Módulo 11 oficial. Aceita com ou sem pontuação.
     * validarCpf() também funciona (nome de método não diferencia maiúsculas).
     */
    public static function validarCPF($cpf)
    {
        return self::cpfValido(self::limpar($cpf));
    }

    /*
     * CNPJ numérico (antigo) ou alfanumérico (novo), Módulo 11 com ASCII - 48.
     * validarCnpj() também funciona.
     */
    public static function validarCNPJ($cnpj)
    {
        return self::cnpjValido(self::limpar($cnpj));
    }

    /*
     * Documento válido sem pontuação e em maiúsculas, pronto para gravar
     * numa coluna VARCHAR(14): '529.982.247-25' => '52998224725',
     * '12.abc.345/01de-35' => '12ABC34501DE35'.
     * Inválido: null, ou DocumentoMaskerHelperException com $lancarExcecao.
     */
    public static function paraBanco($documento, $lancarExcecao = false)
    {
        $limpo = self::limpar($documento);

        if (self::cpfValido($limpo) || self::cnpjValido($limpo)) {
            return $limpo;
        }

        if ($lancarExcecao) {
            throw new DocumentoMaskerHelperException(self::identificarErro($limpo));
        }

        return null;
    }

    /*
     * Documento completo com a máscara, para exibir:
     * CPF 529.982.247-25, CNPJ 11.222.333/0001-81 ou 12.ABC.345/01DE-35.
     * Inválido: CPF_INVALIDO / CNPJ_INVALIDO ou exceção.
     */
    public static function formatar($documento, $lancarExcecao = false)
    {
        $limpo = self::limpar($documento);

        if (self::cpfValido($limpo)) {
            return self::formatarCompletoCpf($limpo);
        }

        if (self::cnpjValido($limpo)) {
            return self::formatarCompletoCnpj($limpo);
        }

        return self::falhar(self::identificarErro($limpo), $lancarExcecao);
    }

    /*
     * Só CPF completo: 529.982.247-25.
     */
    public static function formatarCpf($cpf, $lancarExcecao = false)
    {
        $limpo = self::limpar($cpf);

        if (!self::cpfValido($limpo)) {
            return self::falhar(self::CPF_INVALIDO, $lancarExcecao);
        }

        return self::formatarCompletoCpf($limpo);
    }

    /*
     * Só CNPJ completo (numérico ou alfanumérico): 11.222.333/0001-81.
     */
    public static function formatarCnpj($cnpj, $lancarExcecao = false)
    {
        $limpo = self::limpar($cnpj);

        if (!self::cnpjValido($limpo)) {
            return self::falhar(self::CNPJ_INVALIDO, $lancarExcecao);
        }

        return self::formatarCompletoCnpj($limpo);
    }

    /*
     * 'cpf', 'cnpj' ou null quando o documento não é válido.
     */
    public static function tipo($documento)
    {
        $limpo = self::limpar($documento);

        if (self::cpfValido($limpo)) {
            return self::TIPO_CPF;
        }

        if (self::cnpjValido($limpo)) {
            return self::TIPO_CNPJ;
        }

        return null;
    }

    /*
     * Documento sem pontuação e em maiúsculas: '12.abc.345/01de-35' => '12ABC34501DE35'.
     * Não valida: para gravar no banco, prefira paraBanco().
     */
    public static function limpar($documento)
    {
        $texto = strtoupper(trim(self::texto($documento)));
        $limpo = preg_replace('/[^A-Z0-9]/', '', $texto);

        return $limpo === null ? '' : $limpo;
    }

    // ------------------------------------------------------------------
    // Internos (recebem o documento já limpo)
    // ------------------------------------------------------------------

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
            return self::CPF_INVALIDO;
        }

        return self::CNPJ_INVALIDO;
    }

    private static function falhar($erro, $lancarExcecao)
    {
        if ($lancarExcecao) {
            throw new DocumentoMaskerHelperException($erro);
        }

        return $erro;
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
