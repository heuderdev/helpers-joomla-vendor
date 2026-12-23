<?php

// Bloqueia só o acesso direto pela URL; funciona no Joomla 3 a 6, no Laravel e em PHP puro.
if (!defined('_JEXEC') && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    die('Acesso restrito.');
}

/*
 * Abas (tabs) em HTML, com qualquer nível de aninhamento. Não depende de
 * Bootstrap nem de jQuery: o CSS e o JS saem junto, uma vez por página.
 *
 * ---- 1. Abas simples ---------------------------------------------------
 *
 *   echo TabsHelper::criar('relatorio')
 *       ->aba('Resumo', '<p>Texto do resumo</p>')
 *       ->aba('Detalhes', $htmlDetalhes)
 *       ->gerar();
 *
 * ---- 2. Conteúdo com código: use uma função ----------------------------
 *
 * O que a função imprimir (ou retornar) vira o conteúdo da aba.
 *
 *   ->aba('Tabela', function () use ($linhas) {
 *       echo '<table>...</table>';
 *   })
 *
 * ---- 3. Uma aba por registro: cada() -----------------------------------
 *
 *   echo TabsHelper::criar('grupos')
 *       ->cada($grupos, 'GRUPO {grupo_cnv}', function ($sub, $grupo) {
 *           echo 'Tabela do grupo ' . $grupo->grupo_cnv;
 *       })
 *       ->gerar();
 *
 * {campo} no título é trocado pelo campo do registro (objeto ou array);
 * para lista de valores simples, use {valor}. $grupos pode vir false ou
 * null (consulta que falhou): sai o texto de vazio().
 *
 * ---- 4. Sub-abas: o primeiro parâmetro da função -----------------------
 *
 * A função de toda aba recebe $sub, as sub-abas DELA. O que você adicionar
 * em $sub aparece dentro da aba, depois do conteúdo impresso. Vale para
 * qualquer nível:
 *
 *   echo TabsHelper::criar('ranking')
 *       ->aba('Ranking Quinzenal', function ($sub) use ($quinzenas, $grupos) {
 *           $sub->cada($quinzenas, '{quinzena}', function ($sub, $q) use ($grupos) {
 *               echo '<p>Data base: ' . $q->database . '</p>';
 *
 *               $sub->cada($grupos, 'GRUPO {grupo_cnv}', function ($sub, $g) use ($q) {
 *                   echo 'Tabela de ' . $q->quinzena . ', ' . $g->grupo_cnv;
 *               });
 *           });
 *       })
 *       ->aba('Ranking Final', 'Em breve')
 *       ->gerar();
 *
 * Se a aba não precisa de sub-abas, ignore o parâmetro: function () { ... }.
 *
 * ---- Métodos (todos encadeáveis, menos gerar) --------------------------
 *
 *   aba($titulo, $conteudo, $opcoes)      uma aba; $conteudo é HTML ou função
 *   cada($linhas, $titulo, $fn, $opcoes)  uma aba por registro; $fn recebe
 *                                         ($sub, $linha, $indice); $titulo
 *                                         pode ser function ($linha, $indice)
 *   estilo('botoes', 'abas')              estilo de cada nível, de fora para
 *                                         dentro; níveis além da lista usam o
 *                                         último. Padrão: 'abas' em todos
 *   vazio($html)                          o que mostrar quando não houver abas
 *   classe($css)                          classes extras no elemento externo
 *   linhaUnica(false)                     deixa as abas quebrarem de linha. O
 *                                         padrão mantém todas em uma linha:
 *                                         encolhem para caber e, em tela muito
 *                                         estreita, deslizam para o lado
 *   lembrar()                             reabre a mesma aba ao recarregar a
 *                                         página (ex.: depois de um filtro).
 *                                         Use chave fixa nas abas.
 *   gerar()                               devolve o HTML
 *
 * ---- Opções de cada aba ($opcoes) ---------------------------------------
 *
 *   chave        parte do id no HTML; sem ela, usa a posição (1, 2, 3...).
 *                Em cada(), aceita {campo}: ['chave' => 'grupo-{id}']
 *   ativa        true para iniciar aberta (padrão: a primeira)
 *   visivel      false para não gerar a aba nem executar o conteúdo dela
 *   icone        classes CSS do ícone, ex.: 'fa fa-trophy'
 *   estilo       estilo das sub-abas desta aba
 *   vazio        HTML das sub-abas desta aba quando a lista vier vazia
 *   linha_unica  false para as sub-abas desta aba quebrarem de linha
 *
 * Em cada(), $opcoes também pode ser function ($linha, $indice) que devolve
 * o array, ex.: para marcar `ativa` no período atual.
 *
 * ---- Detalhes ------------------------------------------------------------
 *
 * Estilos: 'abas', 'botoes' ou um nome seu (gera a classe th-<nome>).
 * Cores: sobrescreva as variáveis --th-* no CSS (lista em css()).
 * Título e ícone são escapados; conteúdo e vazio são HTML e NÃO são.
 *
 * Ids no HTML: <id>_<chave> para o painel, <id>_<chave>_aba para o botão e
 * <id>_<chave>_sub_<chave> para sub-abas. Ex.: criar('ranking') e
 * ['chave' => 'final'] geram o painel #ranking_final.
 *
 * Abrir uma aba por link ou por JS: um link para #ranking_final (ou para
 * qualquer id dentro do painel) abre a aba e as que a contêm. Por JS:
 * TabsHelper.abrir('ranking_final').
 *
 * Ao abrir uma aba, o painel dispara o evento `tabs:mostrar` (com bubble),
 * útil para ajustar DataTables e gráficos que estavam ocultos:
 *
 *   document.addEventListener('tabs:mostrar', function (e) {
 *       $(e.target).find('table.dataTable').DataTable().columns.adjust();
 *   });
 *
 * HTML carregado depois (AJAX) é preparado sozinho, desde que a página já
 * tenha o CSS/JS, ou seja, tenha gerado abas ou impresso assets().
 *
 * ---- Árvore em array -----------------------------------------------------
 *
 * Mesmas opções, mais `titulo`, `conteudo` e `abas`:
 *
 *   echo TabsHelper::render([
 *       ['titulo' => 'A', 'conteudo' => 'Texto', 'abas' => [['titulo' => 'A1']]],
 *   ], ['id' => 'x', 'estilo' => 'botoes', 'vazio' => '', 'classe' => '',
 *       'linha_unica' => true, 'lembrar' => false, 'assets' => true]);
 *
 * Com 'assets' => false, o CSS/JS não sai junto: imprima TabsHelper::assets()
 * uma vez no layout. Em processo que atende várias requisições (Laravel
 * Octane, filas), chame TabsHelper::reiniciar() no início de cada uma.
 */

/**
 * Abas (tabs) em HTML com qualquer nível de aninhamento, em API encadeada ou em array.
 *
 * Não depende de Bootstrap nem de jQuery: o CSS e o JS saem junto, uma vez por página.
 * O conteúdo de cada aba é HTML (não escapado) ou uma Closure que imprime/retorna HTML.
 *
 * @see docs/tabs-helper.html
 */
class TabsHelper
{
    private static $assetsImpressos = false;

    /** ids base já usados nesta requisição (id => quantidade). */
    private static $ids = [];

    private static $chavesAba = [
        'titulo', 'conteudo', 'abas', 'chave', 'ativa', 'visivel', 'icone', 'estilo', 'vazio',
        'linha_unica',
    ];

    private $id;
    private $opcoes = [];

    /** null enquanto aba() ou cada() não forem chamados. */
    private $abas = null;

    private function __construct($id)
    {
        $this->id = $id;
    }

    // ------------------------------------------------------------------
    // Montagem encadeada
    // ------------------------------------------------------------------

    /**
     * Começa um conjunto de abas.
     *
     * @param string $id Base dos ids no HTML; use um diferente por conjunto na página (repetido vira id__2, id__3...).
     * @return static
     * @example echo TabsHelper::criar('relatorio')->aba('Resumo', '<p>Texto</p>')->gerar();
     */
    public static function criar($id = 'tabs')
    {
        return new self($id);
    }

    /**
     * Acrescenta uma aba.
     *
     * $conteudo: HTML ou function ($sub) { ... }, em que $sub recebe as sub-abas.
     * Opções da aba: 'chave', 'ativa', 'visivel', 'icone', 'estilo', 'vazio', 'linha_unica'.
     *
     * @param string $titulo Título do botão (escapado).
     * @param string|Closure $conteudo HTML (não escapado) ou Closure($sub) que imprime/retorna o HTML.
     * @param array{chave?: string, ativa?: bool, visivel?: bool, icone?: string, estilo?: string|string[], vazio?: string, linha_unica?: bool} $opcoes Opções desta aba.
     * @return static
     * @throws InvalidArgumentException No gerar(), se o conteúdo não for texto ou houver opção desconhecida.
     */
    public function aba($titulo, $conteudo = '', array $opcoes = [])
    {
        $this->abas = (array) $this->abas;
        $this->abas[] = ['titulo' => (string) $titulo, 'conteudo' => $conteudo] + $opcoes;

        return $this;
    }

    /**
     * Uma aba por registro (objeto, array ou valor simples).
     *
     * $linhas:   array ou Traversable; false/null/[] não geram abas.
     * $titulo:   'GRUPO {grupo_cnv}', com {campo} do registro ({valor} para valor simples),
     *            ou function ($linha, $indice).
     * $conteudo: function ($sub, $linha, $indice).
     * $opcoes:   array igual para todas, ou function ($linha, $indice) que o retorna.
     *            A opção `chave` aceita {campo}.
     *
     * @param array|Traversable|false|null $linhas Registros; vazio não gera abas.
     * @param string|Closure $titulo Modelo com {campo} ou Closure($linha, $indice) que devolve o título.
     * @param Closure $conteudo Closure($sub, $linha, $indice) que imprime/retorna o HTML.
     * @param array<string, mixed>|Closure $opcoes Opções de cada aba (ver aba()) ou Closure($linha, $indice) que as devolve.
     * @return static
     * @throws InvalidArgumentException Se $linhas ou $opcoes tiverem tipo inválido, se a Closure de $opcoes não devolver array ou se {campo} não existir no registro.
     * @example $t->cada($grupos, 'GRUPO {grupo_cnv}', function ($sub, $g) { echo $g->grupo_cnv; });
     */
    public function cada($linhas, $titulo, Closure $conteudo, $opcoes = [])
    {
        if (!$linhas) {
            $linhas = [];
        }

        if (!is_array($linhas) && !$linhas instanceof Traversable) {
            throw new InvalidArgumentException(
                'cada() espera array, Traversable, false ou null em $linhas; recebeu ' . gettype($linhas) . '.'
            );
        }

        if (!$opcoes instanceof Closure && !is_array($opcoes)) {
            throw new InvalidArgumentException('cada() espera array ou função em $opcoes.');
        }

        $this->abas = (array) $this->abas;

        foreach ($linhas as $indice => $linha) {
            $opcoesLinha = $opcoes instanceof Closure ? $opcoes($linha, $indice) : $opcoes;

            if (!is_array($opcoesLinha)) {
                throw new InvalidArgumentException('A função de $opcoes em cada() precisa devolver um array.');
            }

            if (isset($opcoesLinha['chave']) && is_string($opcoesLinha['chave'])) {
                $opcoesLinha['chave'] = self::preencher($opcoesLinha['chave'], $linha);
            }

            $this->aba(
                $titulo instanceof Closure ? $titulo($linha, $indice) : self::preencher($titulo, $linha),
                function ($sub) use ($conteudo, $linha, $indice) {
                    return $conteudo($sub, $linha, $indice);
                },
                $opcoesLinha
            );
        }

        return $this;
    }

    /**
     * Estilo de cada nível, de fora para dentro; níveis além da lista usam o último. Padrão: 'abas'.
     *
     * @param string ...$estilos 'abas', 'botoes' ou um nome seu (gera a classe th-<nome>).
     * @return static
     */
    public function estilo(...$estilos)
    {
        $this->opcoes['estilo'] = $estilos;

        return $this;
    }

    /**
     * HTML mostrado quando não houver abas.
     *
     * @param string $html HTML (não escapado).
     * @return static
     */
    public function vazio($html)
    {
        $this->opcoes['vazio'] = (string) $html;

        return $this;
    }

    /**
     * Classes CSS extras no elemento externo.
     *
     * @param string $classes Classes separadas por espaço.
     * @return static
     */
    public function classe($classes)
    {
        $this->opcoes['classe'] = (string) $classes;

        return $this;
    }

    /**
     * true (padrão): as abas nunca passam para a linha de baixo.
     * false: quebram de linha quando não cabem. Vale para este nível e os internos,
     * que podem trocar com $sub->linhaUnica(...).
     *
     * @param bool $ativar
     * @return static
     */
    public function linhaUnica($ativar = true)
    {
        $this->opcoes['linha_unica'] = (bool) $ativar;

        return $this;
    }

    /**
     * Guarda no navegador (sessionStorage, por aba do navegador) a aba aberta em cada nível
     * e a reabre ao recarregar a página. Só tem efeito no nível externo.
     * Com chave por posição, a aba lembrada muda se a lista mudar de ordem; prefira `chave` fixa.
     *
     * @param bool $ativar
     * @return static
     */
    public function lembrar($ativar = true)
    {
        $this->opcoes['lembrar'] = (bool) $ativar;

        return $this;
    }

    /**
     * Devolve o HTML das abas (não imprime; use echo). As Closures de conteúdo rodam aqui.
     *
     * @return string HTML, com o CSS/JS na primeira chamada da página.
     * @throws InvalidArgumentException Se uma aba for inválida (sem 'titulo', opção desconhecida, conteúdo que não é texto).
     */
    public function gerar()
    {
        return self::render((array) $this->abas, ['id' => $this->id] + $this->opcoes);
    }

    // ------------------------------------------------------------------
    // Árvore em array
    // ------------------------------------------------------------------

    /**
     * Monta as abas a partir de uma árvore em array.
     *
     * Cada aba aceita 'titulo', 'conteudo', 'abas' (sub-abas) e as opções de aba()
     * ('chave', 'ativa', 'visivel', 'icone', 'estilo', 'vazio', 'linha_unica').
     * Opções do conjunto: 'id', 'estilo', 'vazio', 'classe', 'linha_unica', 'lembrar', 'assets'
     * (false = não imprime o CSS/JS; use assets() uma vez no layout).
     *
     * @param array<int, array<string, mixed>> $abas Abas; cada uma com 'titulo' em texto.
     * @param array{id?: string, estilo?: string|string[], vazio?: string, classe?: string, linha_unica?: bool, lembrar?: bool, assets?: bool} $opcoes Opções do conjunto.
     * @return string HTML.
     * @throws InvalidArgumentException Se uma aba ou opção for inválida.
     * @example echo TabsHelper::render([['titulo' => 'A', 'conteudo' => 'Texto']], ['id' => 'x']);
     */
    public static function render(array $abas, array $opcoes = [])
    {
        $padrao = [
            'id' => 'tabs',
            'estilo' => 'abas',
            'vazio' => '',
            'classe' => '',
            'linha_unica' => true,
            'lembrar' => false,
            'assets' => true,
        ];

        self::conferirChaves($opcoes, array_keys($padrao), 'render()');
        $opcoes = array_merge($padrao, $opcoes);

        $estilos = array_values((array) $opcoes['estilo']);

        $html = self::grupo(
            $abas,
            self::idBase($opcoes['id']),
            $estilos ? $estilos : ['abas'],
            (string) $opcoes['vazio'],
            (bool) $opcoes['linha_unica'],
            (string) $opcoes['classe'],
            (bool) $opcoes['lembrar']
        );

        return ($opcoes['assets'] ? self::assets() : '') . $html;
    }

    /**
     * CSS e JS das abas. Retorna vazio a partir da segunda chamada, então o código sai uma vez
     * por página mesmo com vários render().
     *
     * @return string Tags <style> e <script>, ou '' se já foram impressas.
     */
    public static function assets()
    {
        if (self::$assetsImpressos) {
            return '';
        }

        self::$assetsImpressos = true;

        return "<style>\n" . self::css() . "</style>\n<script>\n" . self::js() . "</script>\n";
    }

    /**
     * Esquece os ids usados e volta a imprimir o CSS/JS. Para processos que atendem várias
     * requisições (Octane, filas) e para testes.
     *
     * @return void
     */
    public static function reiniciar()
    {
        self::$assetsImpressos = false;
        self::$ids = [];
    }

    // ------------------------------------------------------------------
    // Montagem
    // ------------------------------------------------------------------

    /*
     * Um nível de abas. Chama a si mesmo para cada `abas` interna.
     * $estilos[0] é o estilo deste nível; os filhos recebem o restante.
     */
    private static function grupo(array $abas, $id, array $estilos, $vazio, $linhaUnica, $classe = '', $lembrar = false)
    {
        $abas = self::normalizar($abas);

        if (!$abas) {
            return $vazio === '' ? '' : '<div class="th-vazio">' . $vazio . '</div>';
        }

        $ativa = 0;

        foreach ($abas as $i => $aba) {
            if (!empty($aba['ativa'])) {
                $ativa = $i;
                break;
            }
        }

        $estilosFilhos = count($estilos) > 1 ? array_slice($estilos, 1) : $estilos;
        $botoes = '';
        $paineis = '';
        $usadas = [];

        foreach ($abas as $i => $aba) {
            $chave = self::sanitizar(isset($aba['chave']) ? $aba['chave'] : '');
            $chave = $chave === '' ? (string) ($i + 1) : $chave;

            while (isset($usadas[$chave])) {
                $chave .= '-' . ($i + 1);
            }

            $usadas[$chave] = true;

            // '_' separa os níveis e não sobrevive à sanitização: sem colisão
            $idAba = $id . '_' . $chave;
            $aberta = $i === $ativa;
            $icone = isset($aba['icone']) && (string) $aba['icone'] !== ''
                ? '<i class="' . self::e($aba['icone']) . '" aria-hidden="true"></i> '
                : '';

            $botoes .= '<button type="button" role="tab" class="th-aba"'
                . ' id="' . $idAba . '_aba" aria-controls="' . $idAba . '"'
                . ' aria-selected="' . ($aberta ? 'true' : 'false') . '"'
                . ($aberta ? '' : ' tabindex="-1"') . '>'
                . $icone . self::e($aba['titulo']) . "</button>\n";

            $paineis .= '<div role="tabpanel" class="th-painel" id="' . $idAba . '" tabindex="0"'
                . ' aria-labelledby="' . $idAba . '_aba"' . ($aberta ? '' : ' hidden') . ">\n"
                . self::painel($aba, $idAba, $estilosFilhos, $vazio, $linhaUnica)
                . "\n</div>\n";
        }

        $estilo = self::sanitizar($estilos[0]);
        $classes = trim('th-tabs th-' . ($estilo === '' ? 'abas' : $estilo)
            . ($linhaUnica ? '' : ' th-quebra') . ' ' . $classe);

        return '<div class="' . self::e($classes) . '" id="' . $id . '"'
            . ($lembrar ? ' data-th-lembrar="1"' : '') . ">\n"
            . '<div class="th-lista" role="tablist">' . "\n" . $botoes . "</div>\n"
            . $paineis . "</div>\n";
    }

    private static function normalizar(array $abas)
    {
        $validas = [];

        foreach ($abas as $aba) {
            if (!is_array($aba) || !isset($aba['titulo']) || !is_scalar($aba['titulo'])) {
                throw new InvalidArgumentException('Cada aba precisa ser um array com a chave "titulo" em texto.');
            }

            self::conferirChaves($aba, self::$chavesAba, 'a aba "' . $aba['titulo'] . '"');

            if (!array_key_exists('visivel', $aba) || $aba['visivel']) {
                $validas[] = $aba;
            }
        }

        return $validas;
    }

    /*
     * Conteúdo seguido das sub-abas, vindas da chave `abas` ou adicionadas
     * em $sub pela função do conteúdo.
     */
    private static function painel(array $aba, $id, array $estilos, $vazio, $linhaUnica)
    {
        $sub = new self($id);
        $html = isset($aba['conteudo']) ? self::conteudo($aba['conteudo'], $sub, $aba['titulo']) : '';
        $filhas = isset($aba['abas']) ? $aba['abas'] : null;

        if ($filhas instanceof Closure) {
            $filhas = $filhas();
        }

        if ($filhas !== null && !is_array($filhas)) {
            throw new InvalidArgumentException('A chave "abas" de "' . $aba['titulo'] . '" precisa ser um array.');
        }

        if ($filhas === null && $sub->abas === null) {
            return $html;
        }

        // O que a função definiu em $sub vence as opções da aba
        $opcoes = $sub->opcoes + $aba;

        return $html . self::grupo(
            array_merge((array) $filhas, (array) $sub->abas),
            $id . '_sub',
            !empty($opcoes['estilo']) ? array_values((array) $opcoes['estilo']) : $estilos,
            isset($opcoes['vazio']) ? (string) $opcoes['vazio'] : $vazio,
            isset($opcoes['linha_unica']) ? (bool) $opcoes['linha_unica'] : $linhaUnica,
            isset($opcoes['classe']) ? $opcoes['classe'] : ''
        );
    }

    /*
     * Aceita só Closure como função: uma string como 'Date' é texto, não
     * chamada. O que a Closure imprimir vem antes do que ela retornar.
     */
    private static function conteudo($conteudo, self $sub, $titulo)
    {
        if (!$conteudo instanceof Closure) {
            return self::texto($conteudo, $titulo);
        }

        $nivel = ob_get_level();
        ob_start();

        try {
            $retorno = $conteudo($sub);
            $impresso = (string) ob_get_clean();
        } catch (Throwable $e) {
            while (ob_get_level() > $nivel) {
                ob_end_clean();
            }

            throw $e;
        }

        // `return $sub->cada(...)` devolve o próprio $sub, que não é conteúdo
        return $impresso . ($retorno === $sub ? '' : self::texto($retorno, $titulo));
    }

    private static function texto($valor, $titulo)
    {
        if ($valor === null || is_scalar($valor) || (is_object($valor) && method_exists($valor, '__toString'))) {
            return (string) $valor;
        }

        throw new InvalidArgumentException(
            'O conteúdo da aba "' . $titulo . '" precisa ser texto (HTML); recebeu ' . gettype($valor) . '.'
        );
    }

    private static function preencher($modelo, $linha)
    {
        if (is_object($linha)) {
            $campos = get_object_vars($linha);
        } else {
            $campos = is_array($linha) ? $linha : ['valor' => $linha];
        }

        return preg_replace_callback('/\{(\w+)\}/u', function ($achado) use ($campos) {
            if (!array_key_exists($achado[1], $campos)) {
                throw new InvalidArgumentException(
                    'Campo {' . $achado[1] . '} não existe no registro. Disponíveis: '
                    . implode(', ', array_keys($campos)) . '.'
                );
            }

            $valor = $campos[$achado[1]];

            if ($valor !== null && !is_scalar($valor) && !(is_object($valor) && method_exists($valor, '__toString'))) {
                throw new InvalidArgumentException('Campo {' . $achado[1] . '} não é texto: ' . gettype($valor) . '.');
            }

            return (string) $valor;
        }, (string) $modelo);
    }

    /** Erro de digitação numa chave vira exceção, em vez de ser ignorado. */
    private static function conferirChaves(array $dados, array $validas, $onde)
    {
        $erradas = array_diff(array_keys($dados), $validas);

        if ($erradas) {
            throw new InvalidArgumentException(
                'Opção desconhecida em ' . $onde . ': ' . implode(', ', $erradas)
                . '. Use: ' . implode(', ', $validas) . '.'
            );
        }
    }

    private static function idBase($id)
    {
        $id = self::sanitizar($id);
        $id = $id === '' ? 'tabs' : $id;

        self::$ids[$id] = isset(self::$ids[$id]) ? self::$ids[$id] + 1 : 1;

        // '__' não aparece em id sanitizado nem entre níveis
        return self::$ids[$id] === 1 ? $id : $id . '__' . self::$ids[$id];
    }

    private static function sanitizar($texto)
    {
        return trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', (string) $texto), '-');
    }

    private static function e($texto)
    {
        return htmlspecialchars((string) $texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    // ------------------------------------------------------------------
    // CSS e JS
    // ------------------------------------------------------------------

    /*
     * Variáveis: --th-texto, --th-texto-ativo, --th-fundo, --th-borda,
     * --th-hover, --th-ativo (fundo do botão ativo) e --th-foco.
     */
    private static function css()
    {
        return <<<'CSS'
.th-tabs { width: 100%; }
.th-lista { display: flex; flex-wrap: nowrap; overflow-x: auto; overflow-y: hidden; margin: 0 0 20px; scrollbar-width: none; }
.th-lista::-webkit-scrollbar { display: none; }
.th-aba { flex: 0 1 auto; margin: 0; white-space: nowrap; font: inherit; font-weight: 700; line-height: 1.5; cursor: pointer; color: var(--th-texto, #003640); }
.th-aba:focus-visible, .th-painel:focus-visible { outline: 2px solid var(--th-foco, #00a091); outline-offset: -3px; }
.th-painel:focus:not(:focus-visible) { outline: none; }
.th-painel[hidden] { display: none !important; }
.th-quebra > .th-lista { flex-wrap: wrap; overflow: visible; }
.th-abas > .th-lista { box-shadow: inset 0 -1px 0 var(--th-borda, #ddd); }
.th-abas > .th-lista > .th-aba { margin: 0 2px 0 0; padding: 10px 15px; background: transparent; border: 1px solid transparent; border-radius: 4px 4px 0 0; }
.th-abas > .th-lista > .th-aba:hover { background: var(--th-hover, #eee); }
.th-abas > .th-lista > .th-aba[aria-selected="true"] { color: var(--th-texto-ativo, #555); background: var(--th-fundo, #fff); border-color: var(--th-borda, #ddd) var(--th-borda, #ddd) var(--th-fundo, #fff); }
.th-botoes > .th-lista { gap: 8px; }
.th-botoes > .th-lista > .th-aba { padding: 8px 16px; background: var(--th-fundo, #fff); border: 1px solid var(--th-borda, #ddd); border-radius: 6px; }
.th-botoes > .th-lista > .th-aba:hover { border-color: var(--th-ativo, #003640); }
.th-botoes > .th-lista > .th-aba[aria-selected="true"] { color: var(--th-fundo, #fff); background: var(--th-ativo, #003640); border-color: var(--th-ativo, #003640); }
.th-tabs > .th-compacta > .th-aba { padding-left: 6px; padding-right: 6px; }
.th-botoes > .th-menor { gap: 4px; }
.th-tabs > .th-menor > .th-aba { font-size: .86em; }
.th-tabs > .th-dobra > .th-aba { white-space: normal; }

CSS;
    }

    private static function js()
    {
        return <<<'JS'
(function () {
    if (window.__tabsHelper) { return; }
    window.__tabsHelper = true;

    function lista(nos) { return Array.prototype.slice.call(nos); }

    // Elementos do seletor dentro de raiz, incluindo a própria raiz
    function todos(raiz, seletor) {
        var achados = lista(raiz.querySelectorAll(seletor));
        if (raiz.matches && raiz.matches(seletor)) { achados.unshift(raiz); }
        return achados;
    }

    function abaDe(evento) {
        var alvo = evento.target;
        return alvo && alvo.closest ? alvo.closest('.th-aba') : null;
    }

    // Se a linha não couber, aplica um passo por vez até caber: menos respiro
    // lateral, letra menor, texto em duas linhas dentro da aba. Se nem assim
    // couber (celular), a lista desliza, sem barra, até a aba selecionada.
    var passos = ['th-compacta', 'th-menor', 'th-dobra'];

    function naoCabe(el) { return el.scrollWidth > el.clientWidth; }

    function ajustar(el) {
        if (!el.clientWidth || getComputedStyle(el).flexWrap !== 'nowrap') { return; }

        var rolagem = el.scrollLeft;
        passos.forEach(function (passo) { el.classList.remove(passo); });
        for (var i = 0; i < passos.length && naoCabe(el); i++) { el.classList.add(passos[i]); }
        if (naoCabe(el)) { el.classList.remove('th-menor', 'th-dobra'); }
        el.scrollLeft = rolagem;

        var aba = el.querySelector('[aria-selected="true"]');
        if (!aba) { return; }

        var l = el.getBoundingClientRect();
        var a = aba.getBoundingClientRect();
        if (a.left < l.left) { el.scrollLeft -= l.left - a.left; }
        if (a.right > l.right) { el.scrollLeft += a.right - l.right; }
    }

    // Também avisa quando uma lista oculta aparece ou a janela muda de tamanho
    var observador = window.ResizeObserver ? new ResizeObserver(function (itens) {
        itens.forEach(function (item) { ajustar(item.target); });
    }) : null;

    // ---- Lembrar a aba aberta (sessionStorage) ----

    function chaveMemoria(raiz) { return 'tabs-helper:' + location.pathname + ':' + raiz.id; }

    function lerMemoria(raiz) {
        try { return JSON.parse(sessionStorage.getItem(chaveMemoria(raiz))) || {}; } catch (e) { return {}; }
    }

    function guardar(aba) {
        var raiz = aba.closest('[data-th-lembrar]');
        if (!raiz) { return; }

        var memoria = lerMemoria(raiz);
        memoria[aba.parentNode.parentNode.id] = aba.id;
        try { sessionStorage.setItem(chaveMemoria(raiz), JSON.stringify(memoria)); } catch (e) {}
    }

    function restaurar(raiz) {
        var memoria = lerMemoria(raiz);

        // De fora para dentro, para o painel externo já estar visível
        todos(raiz, '.th-tabs').forEach(function (grupo) {
            var aba = memoria[grupo.id] ? document.getElementById(memoria[grupo.id]) : null;
            if (aba && aba.parentNode.parentNode === grupo) { abrir(aba, false); }
        });
    }

    // ---- Abrir ----

    // Mexe só nas abas irmãs: os níveis internos guardam a própria seleção
    function abrir(aba, lembrarEscolha) {
        lista(aba.parentNode.children).forEach(function (irma) {
            var ativa = irma === aba;
            var painel = document.getElementById(irma.getAttribute('aria-controls'));
            irma.setAttribute('aria-selected', ativa ? 'true' : 'false');
            irma.tabIndex = ativa ? 0 : -1;
            if (painel) { painel.hidden = !ativa; }
        });

        ajustar(aba.parentNode);
        if (lembrarEscolha) { guardar(aba); }

        var aberto = document.getElementById(aba.getAttribute('aria-controls'));
        if (aberto) { aberto.dispatchEvent(new CustomEvent('tabs:mostrar', { bubbles: true })); }
    }

    // Abre a aba de um painel, botão ou qualquer elemento dentro de um painel,
    // junto com as abas que o contêm. Devolve false se o id não existir.
    function abrirPorId(id) {
        var alvo = id ? document.getElementById(id) : null;
        if (!alvo) { return false; }

        var painel = alvo.classList.contains('th-aba')
            ? document.getElementById(alvo.getAttribute('aria-controls'))
            : alvo.closest('.th-painel');
        var abas = [];

        while (painel) {
            var aba = document.getElementById(painel.getAttribute('aria-labelledby'));
            if (aba) { abas.unshift(aba); }
            painel = painel.parentNode.closest('.th-painel');
        }

        abas.forEach(function (aba) { abrir(aba, true); });
        return abas.length > 0;
    }

    function abrirPeloEndereco() {
        if (location.hash.length > 1) {
            try { abrirPorId(decodeURIComponent(location.hash.slice(1))); } catch (e) {}
        }
    }

    // ---- Preparar (também o HTML que chega depois, por AJAX) ----

    function iniciar(raiz) {
        raiz = raiz || document;

        todos(raiz, '.th-lista').forEach(function (el) {
            if (el.thPreparada) { return; }
            el.thPreparada = true;
            ajustar(el);
            if (observador) { observador.observe(el); }
        });

        todos(raiz, '[data-th-lembrar]').forEach(function (el) {
            if (el.thRestaurada) { return; }
            el.thRestaurada = true;
            restaurar(el);
        });
    }

    function aoCarregar() {
        iniciar(document);
        abrirPeloEndereco();

        if (window.MutationObserver) {
            new MutationObserver(function (mudancas) {
                mudancas.forEach(function (mudanca) {
                    lista(mudanca.addedNodes).forEach(function (no) {
                        if (no.nodeType === 1 && (no.matches('.th-lista, .th-tabs') || no.querySelector('.th-lista'))) {
                            iniciar(no);
                        }
                    });
                });
            }).observe(document.documentElement, { childList: true, subtree: true });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', aoCarregar);
    } else {
        aoCarregar();
    }

    window.addEventListener('hashchange', abrirPeloEndereco);

    document.addEventListener('click', function (evento) {
        var aba = abaDe(evento);
        if (aba) { abrir(aba, true); }
    });

    document.addEventListener('keydown', function (evento) {
        var aba = abaDe(evento);
        if (!aba) { return; }

        var irmas = aba.parentNode.children;
        var atual = Array.prototype.indexOf.call(irmas, aba);
        var destino = { ArrowRight: atual + 1, ArrowLeft: atual - 1, Home: 0, End: irmas.length - 1 }[evento.key];
        if (destino === undefined) { return; }

        evento.preventDefault();
        var nova = irmas[(destino + irmas.length) % irmas.length];
        nova.focus();
        abrir(nova, true);
    });

    // Não sobrescreve um window.TabsHelper de outro script
    if (!window.TabsHelper) { window.TabsHelper = { abrir: abrirPorId, iniciar: iniciar }; }
})();

JS;
    }
}
