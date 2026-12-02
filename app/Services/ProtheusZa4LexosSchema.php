<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Resolve colunas e joins ZA4/ZA5/SC5 para integracao Lexos (nomes variam por ambiente).
 */
final class ProtheusZa4LexosSchema
{
    /**
     * Schema do monitor de erros: ZA4 (pedido/erro), SC5 (Lexos/ped. marketplace), ZA5 opcional (cliente).
     *
     * @return array{
     *   idlexo4: ?string,
     *   idlexo_expr: string,
     *   pedmar4: ?string,
     *   sc5_join_sql: string,
     *   sc5_match_cond: string,
     *   sc5_apply_sql: string,
     *   za5_apply_sql: string,
     *   has_sc5: bool,
     *   has_za5: bool,
     *   client_nome: ?string,
     *   client_cgc: ?string,
     *   notes: list<string>
     * }
     */
    public static function resolvePedidosErro(PDO $pdo): array
    {
        $notes = [];
        $za4Cols = self::tableColumns($pdo, 'ZA4010');
        $hasSc5 = self::tableExists($pdo, 'SC5010');
        $hasZa5 = self::tableExists($pdo, 'ZA5010');

        $idlexo4 = self::pickLexosIdColumn($za4Cols, 'ZA4');
        $pedmar4 = self::pickColumn($za4Cols, ['ZA4_PEDMAR', 'ZA4_PEDMK', 'ZA4_PEDMARKE', 'ZA4_PEDIDO']);

        $idlexoParts = [];
        if ($idlexo4 !== null) {
            $idlexoParts[] = "NULLIF(RTRIM(ZA4.{$idlexo4}), '')";
        }
        if ($hasSc5) {
            $idlexoParts[] = "NULLIF(RTRIM(SC5.C5_ZIDLEX), '')";
        }
        $idlexoExpr = $idlexoParts !== []
            ? 'COALESCE(' . implode(', ', $idlexoParts) . ", '')"
            : "''";

        if ($idlexo4 === null && $hasSc5) {
            $notes[] = 'ID Lexos via SC5.C5_ZIDLEX (ZA4 sem coluna *IDLEX*).';
        }

        $sc5MatchCond = '1 = 0';
        $sc5Join = '1 = 0';
        $sc5Apply = '';
        if ($hasSc5) {
            $match = [];
            if ($idlexo4 !== null) {
                $match[] = 'RTRIM(SC5.C5_ZIDLEX) = RTRIM(ZA4.' . $idlexo4 . ')';
            }
            if ($pedmar4 !== null) {
                $match[] = 'RTRIM(SC5.C5_PEDMAR) = RTRIM(ZA4.' . $pedmar4 . ')';
            }
            $sc5MatchCond = $match !== [] ? '(' . implode(' OR ', $match) . ')' : '1 = 1';
            $sc5Join = 'SC5.C5_FILIAL = ZA4.ZA4_FILIAL AND ' . $sc5MatchCond;
            $sc5Apply = '
OUTER APPLY (
    SELECT TOP 1 SC5.C5_ZIDLEX, SC5.C5_PEDMAR, SC5.C5_ZMAKET
    FROM ' . ProtheusSqlHelper::tbl('SC5010', 'SC5') . '
    WHERE SC5.C5_FILIAL = ZA4.ZA4_FILIAL
        AND SC5.D_E_L_E_T_ = \' \'
        AND ' . $sc5MatchCond . '
) SC5';
        }

        $za5Apply = '';
        $clientNome = null;
        $clientCgc = null;
        if ($hasZa5) {
            $za5Cols = self::tableColumns($pdo, 'ZA5010');
            $pedmar5 = self::pickColumn($za5Cols, ['ZA5_PEDMAR', 'ZA5_PEDMK', 'ZA5_PEDIDO']);
            $clientNome = self::pickColumn($za5Cols, [
                'ZA5_NOME', 'ZA5_NOMCLI', 'ZA5_CLIENTE', 'ZA5_RAZAO', 'ZA5_NOMCLI',
            ]);
            $clientCgc = self::pickColumn($za5Cols, [
                'ZA5_CGC', 'ZA5_CPF', 'ZA5_CNPJ', 'ZA5_CGCCPF', 'ZA5_CPFCLI',
            ]);

            $applyWhere = [
                'ZA5.ZA5_FILIAL = ZA4.ZA4_FILIAL',
                "ZA5.D_E_L_E_T_ = ' '",
            ];
            if ($pedmar4 !== null && $pedmar5 !== null) {
                $applyWhere[] = 'RTRIM(ZA5.' . $pedmar5 . ') = RTRIM(ZA4.' . $pedmar4 . ')';
                $notes[] = 'ZA5 (cliente): vinculo por pedido marketplace (' . $pedmar4 . ').';
            } else {
                $shared = self::pickSharedJoinColumn($za4Cols, $za5Cols);
                if ($shared !== null) {
                    $applyWhere[] = 'RTRIM(ZA5.' . $shared['za5'] . ') = RTRIM(ZA4.' . $shared['za4'] . ')';
                    $notes[] = 'ZA5 (cliente): vinculo por ' . $shared['za4'] . '.';
                } else {
                    $notes[] = 'ZA5 (cliente): apenas por filial (sem chave pedido detectada).';
                }
            }

            $za5Select = ['ZA5.ZA5_FILIAL'];
            if ($clientNome !== null) {
                $za5Select[] = 'ZA5.' . $clientNome;
            }
            if ($clientCgc !== null) {
                $za5Select[] = 'ZA5.' . $clientCgc;
            }
            $za5Apply = '
OUTER APPLY (
    SELECT TOP 1 ' . implode(', ', array_unique($za5Select)) . '
    FROM ' . ProtheusSqlHelper::tbl('ZA5010', 'ZA5') . '
    WHERE ' . implode(' AND ', $applyWhere) . '
) ZA5';
        }

        $notes[] = 'Pedidos e erros em ZA4; SC5 para Lexos; ZA5 somente dados de cliente (opcional).';

        return [
            'idlexo4' => $idlexo4,
            'idlexo_expr' => $idlexoExpr,
            'pedmar4' => $pedmar4,
            'sc5_join_sql' => $sc5Join,
            'sc5_match_cond' => $sc5MatchCond,
            'sc5_apply_sql' => $sc5Apply,
            'za5_apply_sql' => $za5Apply,
            'has_sc5' => $hasSc5,
            'has_za5' => $hasZa5,
            'client_nome' => $clientNome,
            'client_cgc' => $clientCgc,
            'notes' => $notes,
        ];
    }

    /**
     * SQL para join ZA4 em consultas que partem de SC5 (ex.: monitor de pedidos NF).
     *
     * @return array{join_sql: string, pedmar_col: string, notes: list<string>}
     */
    public static function resolveZa4JoinFromSc5(PDO $pdo): array
    {
        $za4Cols = self::tableColumns($pdo, 'ZA4010');
        $idlexo4 = self::pickLexosIdColumn($za4Cols, 'ZA4');
        $pedmar4 = self::pickColumn($za4Cols, ['ZA4_PEDMAR', 'ZA4_PEDMK', 'ZA4_PEDMARKE', 'ZA4_PEDIDO']);
        $pedmarCol = $pedmar4 ?? 'ZA4_PEDMAR';

        if ($idlexo4 !== null) {
            return [
                'join_sql' => 'SC5.C5_FILIAL = ZA4.ZA4_FILIAL AND RTRIM(ZA4.' . $idlexo4 . ') = RTRIM(SC5.C5_ZIDLEX)',
                'pedmar_col' => $pedmarCol,
                'notes' => [],
            ];
        }

        if ($pedmar4 !== null) {
            return [
                'join_sql' => 'SC5.C5_FILIAL = ZA4.ZA4_FILIAL AND RTRIM(ZA4.' . $pedmar4 . ') = RTRIM(SC5.C5_PEDMAR)',
                'pedmar_col' => $pedmarCol,
                'notes' => ['ZA4: join por ' . $pedmar4 . ' (sem coluna ID Lexos em ZA4).'],
            ];
        }

        return [
            'join_sql' => 'SC5.C5_FILIAL = ZA4.ZA4_FILIAL',
            'pedmar_col' => $pedmarCol,
            'notes' => ['ZA4: join apenas por filial (sem coluna ID Lexos/pedmar em ZA4).'],
        ];
    }

    /**
     * @param list<string> $cols
     */
    private static function pickLexosIdColumn(array $cols, string $prefix): ?string
    {
        $byFragment = self::pickColumnContaining($cols, 'IDLEX');
        if ($byFragment !== null) {
            return $byFragment;
        }

        return self::pickColumn($cols, [
            $prefix . '_IDLEXO',
            $prefix . '_IDLEXOS',
            $prefix . '_IDLEX',
            $prefix . '_ID_LEX',
            $prefix . '_CODLEX',
        ]);
    }

    /**
     * @param list<string> $za4Cols
     * @param list<string> $za5Cols
     * @return array{za4: string, za5: string}|null
     */
    private static function pickSharedJoinColumn(array $za4Cols, array $za5Cols): ?array
    {
        $skip = ['D_E_L_E_T_', 'R_E_C_N_O_', 'R_E_C_D_E_L_'];
        foreach ($za4Cols as $za4) {
            if (!str_starts_with($za4, 'ZA4_')) {
                continue;
            }
            foreach ($skip as $s) {
                if (str_starts_with($za4, $s)) {
                    continue 2;
                }
            }
            $suffix = substr($za4, 3);
            $za5 = 'ZA5' . $suffix;
            if (in_array($za5, $za5Cols, true)) {
                return ['za4' => $za4, 'za5' => $za5];
            }
        }

        return null;
    }

    /**
     * @param list<string> $available
     */
    private static function pickColumnContaining(array $available, string $fragment): ?string
    {
        $fragment = strtoupper($fragment);
        foreach ($available as $col) {
            if (str_contains(strtoupper($col), $fragment)) {
                return $col;
            }
        }

        return null;
    }

    /**
     * @param list<string> $available
     * @param list<string> $candidates
     */
    private static function pickColumn(array $available, array $candidates): ?string
    {
        $set = array_flip($available);
        foreach ($candidates as $candidate) {
            $key = strtoupper($candidate);
            if (isset($set[$key])) {
                return $key;
            }
        }

        return null;
    }

    private static function tableExists(PDO $pdo, string $table): bool
    {
        $stmt = $pdo->prepare(
            'SELECT 1 AS ok FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_NAME = :table'
        );
        $stmt->execute([':table' => $table]);

        return is_array($stmt->fetch());
    }

    /** Coluna de valor total no SC5 (nome varia por versao/customizacao). */
    public static function resolveSc5ValorColumn(PDO $pdo): ?string
    {
        $cols = self::tableColumns($pdo, 'SC5010');
        foreach (['C5_VALOR', 'C5_VALBRUT', 'C5_TOTAL', 'C5_VALMERC', 'C5_VLRTOT'] as $candidate) {
            if (in_array($candidate, $cols, true)) {
                return $candidate;
            }
        }

        return null;
    }

    /** Data de aprovacao do pedido (SC5 — campo customizado por ambiente). */
    public static function resolveSc5DataAprovacaoColumn(PDO $pdo): ?string
    {
        $cols = self::tableColumns($pdo, 'SC5010');
        foreach ([
            'C5_ZDTAPRO', 'C5_ZDAPRO', 'C5_DAPROV', 'C5_ZAPROV', 'C5_DATAAPR', 'C5_DTAPRO',
            'C5_ZDTAPR', 'C5_DTAPR', 'C5_ZAPROVA',
        ] as $candidate) {
            if (in_array($candidate, $cols, true)) {
                return $candidate;
            }
        }

        return self::pickColumnContaining($cols, 'APROV')
            ?? self::pickColumnContaining($cols, 'DTAPR');
    }

    /** Data de aprovacao no cadastro ZA4 (quando o SC5 nao expõe o campo). */
    public static function resolveZa4DataAprovacaoColumn(PDO $pdo): ?string
    {
        $cols = self::tableColumns($pdo, 'ZA4010');
        foreach ([
            'ZA4_DTAPRO', 'ZA4_ZDTAPRO', 'ZA4_DAPROV', 'ZA4_ZAPROV', 'ZA4_DATAAPR', 'ZA4_DTAPRO',
            'ZA4_ZDTAPR', 'ZA4_DTAPR',
        ] as $candidate) {
            if (in_array($candidate, $cols, true)) {
                return $candidate;
            }
        }

        return self::pickColumnContaining($cols, 'APROV')
            ?? self::pickColumnContaining($cols, 'DTAPR');
    }

    /** ID Hub na NF (SF2), quando existir. */
    public static function resolveSf2IdHubColumn(PDO $pdo): ?string
    {
        $cols = self::tableColumns($pdo, 'SF2010');

        return self::pickColumn($cols, ['F2_IDHUB', 'F2_IDHUB2', 'F2_ZIDHUB', 'F2_IDHUB2B'])
            ?? self::pickColumnContaining($cols, 'IDHUB');
    }

    /** Data do pedido de venda (SC5). */
    public static function resolveSc5EmissaoColumn(PDO $pdo): ?string
    {
        $cols = self::tableColumns($pdo, 'SC5010');
        foreach (['C5_EMISSAO', 'C5_DATA', 'C5_ZDTENV', 'C5_EMISS', 'C5_DATEMIS'] as $candidate) {
            if (in_array($candidate, $cols, true)) {
                return $candidate;
            }
        }

        return self::pickColumnContaining($cols, 'EMISSAO')
            ?? self::pickColumnContaining($cols, 'EMIS');
    }

    /** Canal / origem do pedido (SC5 custom). */
    public static function resolveSc5OrigemColumn(PDO $pdo): ?string
    {
        $cols = self::tableColumns($pdo, 'SC5010');
        foreach (['C5_ZORIGEM', 'C5_ORIGEM', 'C5_ZCANAL', 'C5_CANAL', 'C5_ZMKT', 'C5_ZFONTE'] as $candidate) {
            if (in_array($candidate, $cols, true)) {
                return $candidate;
            }
        }

        return self::pickColumnContaining($cols, 'ORIGEM')
            ?? self::pickColumnContaining($cols, 'CANAL');
    }

    /** Usuario que interagiu / aprovou no SC5 (nome varia por customizacao). */
    public static function resolveSc5UsuarioColumn(PDO $pdo): ?string
    {
        $cols = self::tableColumns($pdo, 'SC5010');
        foreach ([
            'C5_ZUSUAPRO', 'C5_USUAPR', 'C5_ZUSUAPR', 'C5_USERAPR', 'C5_USUARIO',
            'C5_ZUSER', 'C5_USER', 'C5_LIBEROK', 'C5_ZLIBAPR', 'C5_ZUSU',
        ] as $candidate) {
            if (in_array($candidate, $cols, true)) {
                return $candidate;
            }
        }

        $usuario = self::pickColumnContaining($cols, 'USUAPR')
            ?? self::pickColumnContaining($cols, 'USUARIO');
        if ($usuario !== null) {
            return $usuario;
        }

        foreach ($cols as $col) {
            if (str_contains($col, 'USER') && !str_contains($col, 'UPD')) {
                return $col;
            }
        }

        return null;
    }

    /** Usuario no cadastro ZA4 (integracao Lexos). */
    public static function resolveZa4UsuarioColumn(PDO $pdo): ?string
    {
        $cols = self::tableColumns($pdo, 'ZA4010');
        foreach ([
            'ZA4_USUARIO', 'ZA4_USER', 'ZA4_ZUSER', 'ZA4_USUAPR', 'ZA4_ZUSUAPR', 'ZA4_OPER',
        ] as $candidate) {
            if (in_array($candidate, $cols, true)) {
                return $candidate;
            }
        }

        return self::pickColumnContaining($cols, 'USUAPR')
            ?? self::pickColumnContaining($cols, 'USUARIO');
    }

    /** Marketplace no ZA4. */
    public static function resolveZa4MarketColumn(PDO $pdo): ?string
    {
        $cols = self::tableColumns($pdo, 'ZA4010');

        return self::pickColumn($cols, ['ZA4_MARKET', 'ZA4_MKT', 'ZA4_ZMAKET', 'ZA4_CANAL']);
    }

    /** Status / situacao no ZA4 (integracao). */
    public static function resolveZa4StatusColumn(PDO $pdo): ?string
    {
        $cols = self::tableColumns($pdo, 'ZA4010');

        return self::pickColumn($cols, ['ZA4_STATUS', 'ZA4_SIT', 'ZA4_SITUAC', 'ZA4_SITINT', 'ZA4_SITPED'])
            ?? self::pickColumnContaining($cols, 'STATUS')
            ?? self::pickColumnContaining($cols, 'SITPED');
    }

    /** Hora do pedido na integracao ZA4 (varchar HH:MM). */
    public static function resolveZa4HoraColumn(PDO $pdo): ?string
    {
        $cols = self::tableColumns($pdo, 'ZA4010');

        return self::pickColumn($cols, ['ZA4_HORA', 'ZA4_HRPED', 'ZA4_HRCRI', 'ZA4_HORACR']);
    }

    /** Data/hora de criacao do pedido na integracao ZA4. */
    public static function resolveZa4DataCriacaoColumn(PDO $pdo): ?string
    {
        $cols = self::tableColumns($pdo, 'ZA4010');

        return self::pickColumn($cols, ['ZA4_DTCRI', 'ZA4_DTINC', 'ZA4_DTCAD']);
    }

    /** Mensagem de erro / observacao no ZA4. */
    public static function resolveZa4ErroColumn(PDO $pdo): ?string
    {
        $cols = self::tableColumns($pdo, 'ZA4010');

        return self::pickColumn($cols, ['ZA4_ERRO', 'ZA4_MSG', 'ZA4_MSGER', 'ZA4_MENSAG', 'ZA4_LOG', 'ZA4_OBS', 'ZA4_OBSERV']);
    }

    /**
     * Campos de status/situacao no SC5 (customizacoes variam por ambiente).
     *
     * @return list<string>
     */
    /** Coluna de SKU/codigo no item do pedido (SC6). */
    public static function resolveSc6SkuColumn(PDO $pdo): ?string
    {
        $cols = self::tableColumns($pdo, 'SC6010');
        if ($cols === []) {
            return null;
        }

        return self::pickColumn($cols, [
            'C6_ZSKU', 'C6_SKU', 'C6_CODSKU', 'C6_CODIGO', 'C6_COD', 'C6_PRODUTO', 'C6_PROD',
        ]) ?? 'C6_PRODUTO';
    }

    public static function resolveSc6QtyColumn(PDO $pdo): ?string
    {
        $cols = self::tableColumns($pdo, 'SC6010');
        if ($cols === []) {
            return null;
        }

        return self::pickColumn($cols, ['C6_QTDVEN', 'C6_QTD', 'C6_QUANT', 'C6_QTDE']) ?? 'C6_QTDVEN';
    }

    public static function resolveSc5PedidoStatusColumns(PDO $pdo): array
    {
        $cols = self::tableColumns($pdo, 'SC5010');
        $found = [];
        foreach ([
            'C5_CONAPRO', 'C5_BLQ', 'C5_LIBEROK', 'C5_MSBLQL', 'C5_NOTA', 'C5_FECENT',
            'C5_FECHA', 'C5_TIPO', 'C5_ZSTATUS', 'C5_STATUS', 'C5_SIT', 'C5_SITUAC',
        ] as $candidate) {
            if (in_array($candidate, $cols, true)) {
                $found[] = $candidate;
            }
        }

        foreach ($cols as $col) {
            if (count($found) >= 8) {
                break;
            }
            if (!str_starts_with($col, 'C5_')) {
                continue;
            }
            if (preg_match('/(SIT|STAT|LIBER|BLQ|CANC|FECENT|MSBLQ)/i', $col) && !in_array($col, $found, true)) {
                $found[] = $col;
            }
        }

        return $found;
    }

    /**
     * @return list<string>
     */
    private static function tableColumns(PDO $pdo, string $table): array
    {
        $stmt = $pdo->prepare(
            'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = :table ORDER BY ORDINAL_POSITION'
        );
        $stmt->execute([':table' => $table]);
        $rows = $stmt->fetchAll();
        if (!is_array($rows)) {
            return [];
        }

        return array_map(
            static fn (array $row): string => strtoupper((string) ($row['COLUMN_NAME'] ?? '')),
            $rows
        );
    }
}
