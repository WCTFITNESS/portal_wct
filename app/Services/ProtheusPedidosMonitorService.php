<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use Shuchkin\SimpleXLSXGen;

/**
 * Monitor de pedidos / notas fiscais marketplace no Protheus (visao completa).
 */
class ProtheusPedidosMonitorService
{
    /** @var list<string> */
    private const EXCLUDED_TRANSPORTES = ['000006', '000176', '000177', '000179', '000265'];

    /**
     * Canais exibidos no filtro mesmo sem registro no recorte do monitor (romaneio pendente).
     *
     * @var list<string>
     */
    private const MARKETPLACES_PADRAO = [
        'AMAZON',
        'DECATHLON',
        'LEXOS ERP',
        'MERCADO LIVRE',
        'WEB CONTINENTAL',
    ];

    /** Cores alinhadas ao monitor na tela (hex sem #, formato ARGB no XLSX via FF prefix interno). */
    private const COLOR_HEADER = 'F1F5F9';
    private const COLOR_ROW_ROMANEIO = 'FEF9C3';
    private const COLOR_ROW_LIBERACAO = 'FFEDD5';
    private const COLOR_CELL_ROMANEIO_EMPTY = 'FDE047';
    private const COLOR_CELL_LIBERACAO_EMPTY = 'FDBA74';
    private const COLOR_MISSING = 'FEF2F2';
    private const COLOR_MISSING_TEXT = '991B1B';

    /** @var list<string> */
    private const EXPORT_HIGHLIGHT_COLUMNS = ['ROMANEIO', 'DT_SAIDA'];

    private const QUERY_TIMEOUT_SEC = 90;

    private const RASTREIO_MES_QUERY_TIMEOUT_SEC = 150;

    /** Acima disso usa match completo (lotes grandes). */
    private const PEDIDO_FAST_LOOKUP_MAX = 50;

    /** Notas (Doc) aceitas numa consulta. */
    public const MAX_DOC_BATCH = 1000;

    /** Chaves NF por consulta, para ficar abaixo do limite de 2100 parametros do SQL Server. */
    private const NF_ENRICH_CHUNK = 300;

    /** Series encontradas para o lote de notas. */
    private const MAX_NF_KEY_ROWS = 4000;

    private const MAX_RESULT_ROWS = 8000;

    /** @var array{join_sql: string, pedmar_col: string, notes: list<string>}|null */
    private ?array $za4JoinMeta = null;

    private ?string $sc5ValorCol = null;

    private ?string $sc5AprovacaoCol = null;

    private ?string $za4AprovacaoCol = null;

    private ?string $sf2IdHubCol = null;

    private ?string $sc5EmissaoCol = null;

    private ?string $sc5OrigemCol = null;

    private ?string $sc5UsuarioCol = null;

    private ?string $za4UsuarioCol = null;

    private ?string $za4MarketCol = null;

    private ?string $za4StatusCol = null;

    private ?string $za4ErroCol = null;

    private ?string $za4HoraCol = null;

    private ?string $za4DtCriCol = null;

    /** @var list<string>|null */
    private ?array $sc5StatusCols = null;

    private ?string $sc6SkuCol = null;

    private ?string $sc6QtyCol = null;

    private const RASTREIO_DOC_MAX_ROWS = 3000;

    public function __construct(
        private ProtheusConnectionService $connectionService
    ) {
    }

    /** @return array<string, string> */
    public static function rastreioDocumentoColumns(): array
    {
        return [
            'STATUS_REGISTRO' => 'Registro PV',
            'PED_Marketplace' => 'Pedido MKP',
            'F2_DOC' => 'Nota fiscal',
            'F2_SERIE' => 'Serie',
            'DT_PEDIDO' => 'Data/hora pedido',
            'F2_EMISSAO' => 'Data NF',
            'PED_INTERNO' => 'Ped. Protheus',
            'COD_CLIENTE' => 'Cod. cliente',
            'CPF_CNPJ' => 'CPF/CNPJ',
            'RAZAO_SOCIAL' => 'Nome do cliente',
            'SKUS_PEDIDO' => 'SKU',
            'DT_APROVACAO' => 'Aprovacao',
            'STATUS_SC5' => 'Status pedido (SC5)',
            'STATUS_ZA4' => 'Status integracao (ZA4)',
            'ERRO_ZA4' => 'Msg. ZA4',
            'STATUS_NF_TRANSMISSAO' => 'NF transmissao',
            'SEFAZ_STATUS' => 'Status SEFAZ',
            'TEM_ROMANEIO' => 'Romaneio',
            'TEM_EDI' => 'EDI',
            'STATUS_ENTREGA' => 'Status entrega',
            'TRANSP_COD' => 'Transp. cod.',
            'TRANSP_NOME' => 'Transportadora',
            'ORIGEM' => 'Origem / canal',
            'Marketplace' => 'Marketplace',
            'USUARIO_INTERACAO' => 'Usuario',
            'ID_HUB' => 'ID Hub',
        ];
    }

    /** @return array<string, string> coluna SQL => rotulo na planilha */
    public static function exportColumns(): array
    {
        return [
            'F2_FILIAL' => 'Filial',
            'F2_DOC' => 'Nota',
            'F2_SERIE' => 'Serie',
            'F2_CHVNFE' => 'Chave NF-e',
            'CPF_CNPJ' => 'CPF/CNPJ',
            'F2_EMISSAO' => 'Emissao NF',
            'F2_VALBRUT' => 'Valor bruto',
            'ROMANEIO' => 'Nº romaneio',
            'TEM_ROMANEIO' => 'Romaneio',
            'TEM_EDI' => 'EDI',
            'SEFAZ_STATUS' => 'SEFAZ',
            'DT_SAIDA' => 'Data saida',
            'HR_SAIDA' => 'Hora saida',
            'TRANSP_COD' => 'Transp. cod.',
            'TRANSP_NOME' => 'Transportadora',
            'STATUS_ENTREGA' => 'Status da entrega',
            'PED_Marketplace' => 'Ped. marketplace',
            'DT_APROVACAO' => 'Data aprovacao',
            'RAZAO_SOCIAL' => 'Razao social',
            'ID_HUB' => 'ID Hub',
            'Marketplace' => 'Marketplace',
            'PED_INTERNO' => 'Ped. interno',
            'F2_CLIENTE' => 'Cliente',
            'F2_LOJA' => 'Loja',
            'GW1_SITINT' => 'SIT. INT.',
        ];
    }

    public static function formatCpfCnpj(mixed $value): string
    {
        return ProtheusRomaneioMonitorService::formatCpfCnpj($value);
    }

    public static function formatChaveNfe(mixed $value): string
    {
        return ProtheusRomaneioMonitorService::formatChaveNfe($value);
    }

    public static function formatSitIntLabel(mixed $value): string
    {
        return ProtheusRomaneioMonitorService::formatSitIntLabel($value);
    }

    public static function formatDataAprovacao(mixed $value): string
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return '';
        }
        if (preg_match('/^\d{8}$/', $raw)) {
            return substr($raw, 6, 2) . '/' . substr($raw, 4, 2) . '/' . substr($raw, 0, 4);
        }
        if (preg_match('/^\d{14}$/', $raw)) {
            return substr($raw, 6, 2) . '/' . substr($raw, 4, 2) . '/' . substr($raw, 0, 4)
                . ' ' . substr($raw, 8, 2) . ':' . substr($raw, 10, 2) . ':' . substr($raw, 12, 2);
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})/', $raw, $m)) {
            return $m[3] . '/' . $m[2] . '/' . $m[1] . ' ' . $m[4] . ':' . $m[5] . ':' . $m[6];
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m)) {
            return $m[3] . '/' . $m[2] . '/' . $m[1];
        }

        return $raw;
    }

    /**
     * Gera XLSX com todos os registros do filtro (sem paginacao).
     */
    public function exportToXlsx(
        string $filial,
        string $emissaoDe,
        string $emissaoAte,
        string $marketplace = '',
        string $docsCsv = '',
        string $pedidosCsv = '',
        string $cpfCnpj = '',
        string $saidaDe = '',
        string $saidaAte = '',
        string $filtroRomaneio = '',
        string $filtroEdi = '',
        string $filtroSefaz = ''
    ): string {
        if (function_exists('set_time_limit')) {
            set_time_limit(600);
        }
        $pdo = $this->connectionService->connect();
        $this->applyQueryTimeout($pdo);
        $ctx = $this->buildFilterContext(
            $filial,
            $emissaoDe,
            $emissaoAte,
            $marketplace,
            $docsCsv,
            $pedidosCsv,
            $cpfCnpj,
            $saidaDe,
            $saidaAte,
            $filtroRomaneio,
            $filtroEdi,
            $filtroSefaz
        );
        $this->assertPedidoOrDocBatchRequired($ctx);
        if (!empty($ctx['batch_ids'])) {
            $rows = $this->fetchBatchRows($pdo, $ctx);
            $foundBatch = $this->needsBatchLookup($ctx)
                ? $this->collectFoundBatchFromResultRows($ctx, $rows)
                : ['docs' => [], 'pedidos' => [], 'cpfs' => []];
        } else {
            $rows = $this->fetchAll($pdo, $ctx);
            $foundBatch = $this->needsBatchLookup($ctx)
                ? $this->fetchFoundBatchIdentifiersLite($pdo, $ctx)
                : ['docs' => [], 'pedidos' => [], 'cpfs' => []];
        }
        $rows = $this->applyStatusFilters($this->enrichRowsWithStatuses($rows), $ctx);
        $missingDocs = ProtheusSqlHelper::missingFromBatch($ctx['docs'], $foundBatch['docs']);
        $missingPedidos = ProtheusSqlHelper::missingFromBatch($ctx['pedidos'], $foundBatch['pedidos']);
        $missingCpfs = ProtheusSqlHelper::missingFromBatch($ctx['cpfs'], $foundBatch['cpfs']);
        $missingPedidosMotivos = $this->diagnoseMissingPedidos($pdo, $ctx, $missingPedidos);
        $columns = self::exportColumns();

        $headerRow = [];
        foreach (array_values($columns) as $label) {
            $headerRow[] = $this->exportHeaderCell((string) $label);
        }
        $sheet = [$headerRow];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $line = [];
            foreach (array_keys($columns) as $key) {
                $text = $this->displayCellText((string) $key, $row[$key] ?? null);
                $line[] = $this->exportDataCell($row, (string) $key, $text);
            }
            $sheet[] = $line;
        }

        $dir = $this->exportDirectory();
        $safeFilial = preg_replace('/[^0-9]/', '', $this->normalizeFilial($filial)) ?: 'filial';
        $fileName = sprintf(
            'monitor_pedidos_%s_%s.xlsx',
            $safeFilial,
            date('Ymd_His')
        );
        $fullPath = $dir . DIRECTORY_SEPARATOR . $fileName;

        require_once __DIR__ . '/../Lib/SimpleXLSXGen.php';
        $xlsx = SimpleXLSXGen::fromArray($sheet, 'Pedidos');
        $this->attachMissingExportSheet($xlsx, $missingDocs, $missingPedidos, $missingCpfs, $missingPedidosMotivos);
        if (!$xlsx->saveAs($fullPath)) {
            throw new \RuntimeException('Nao foi possivel gravar o arquivo de exportacao.');
        }

        return $fullPath;
    }

    /**
     * @return list<string>
     */
    public function listMarketplaces(string $filial, string $emissaoDe, string $emissaoAte): array
    {
        $pdo = $this->connectionService->connect();
        $ctx = $this->buildFilterContext($filial, $emissaoDe, $emissaoAte, '', '', '');

        $lista = $this->fetchDistinctMarketplaces($pdo, $ctx);

        return $this->mergeMarketplaceOptions($lista);
    }

    /** @return list<string> */
    public function defaultMarketplaceOptions(): array
    {
        return $this->mergeMarketplaceOptions([]);
    }

    public function hasBatchLookupFilters(string $docsCsv, string $pedidosCsv, string $cpfCnpj = ''): bool
    {
        return $this->parseBatchFilter($docsCsv) !== []
            || $this->parseBatchFilter($pedidosCsv) !== []
            || $this->parseCpfCnpjBatchFilter($cpfCnpj) !== [];
    }

    /** Consulta permitida apenas com nota ou pedido marketplace em lote (CPF e datas sao filtros adicionais). */
    public function hasPedidoOrDocBatchFilters(string $docsCsv, string $pedidosCsv): bool
    {
        return $this->parseBatchFilter($docsCsv) !== []
            || $this->parseBatchFilter($pedidosCsv) !== [];
    }

    public function hasStatusSearchFilters(string $filtroRomaneio, string $filtroEdi, string $filtroSefaz): bool
    {
        return $this->normalizeRomaneioFilter($filtroRomaneio) !== ''
            || $this->normalizeEdiFilter($filtroEdi) !== ''
            || $this->normalizeSefazFilter($filtroSefaz) !== '';
    }

    /** Nota/pedido em lote OU filtro Romaneio/EDI/SEFAZ. */
    public function hasAllowedSearchFilters(
        string $docsCsv,
        string $pedidosCsv,
        string $filtroRomaneio = '',
        string $filtroEdi = '',
        string $filtroSefaz = ''
    ): bool {
        return $this->hasPedidoOrDocBatchFilters($docsCsv, $pedidosCsv)
            || $this->hasStatusSearchFilters($filtroRomaneio, $filtroEdi, $filtroSefaz);
    }

    /**
     * @param array{params: array<string, string>, docs: list<string>, pedidos: list<string>, cpfs: list<string>, saida_filter: bool} $ctx
     * @return list<string>
     */
    private function fetchDistinctMarketplaces(PDO $pdo, array $ctx): array
    {
        $params = $ctx['params'];
        $transports = implode(',', array_map(
            static fn (string $code): string => "'" . str_replace("'", "''", $code) . "'",
            self::EXCLUDED_TRANSPORTES
        ));

        $sf2 = ProtheusSqlHelper::tbl('SF2010', 'SF2');
        $sc5 = ProtheusSqlHelper::tbl('SC5010', 'SC5');

        $sql = 'SELECT DISTINCT RTRIM(SC5.C5_ZMAKET) AS marketplace
FROM ' . $sf2 . '
INNER JOIN ' . $sc5 . '
    ON SC5.C5_FILIAL = SF2.F2_FILIAL
    AND SC5.C5_NOTA = SF2.F2_DOC
    AND SC5.C5_SERIE = SF2.F2_SERIE
    AND SC5.D_E_L_E_T_ = \' \'
WHERE SF2.D_E_L_E_T_ = \' \'
    AND SF2.F2_FILIAL = :filial
    AND SF2.F2_TRANSP NOT IN (' . $transports . ')
    AND SF2.F2_EMISSAO BETWEEN :emissao_de AND :emissao_ate
    AND RTRIM(ISNULL(SC5.C5_ZMAKET, \'\')) <> \'\'';

        $sql .= ' ORDER BY marketplace';

        $stmt = $pdo->prepare($sql);
        $stmt->execute(ProtheusSqlHelper::paramsSemMarketplaceSeLike($params));
        $rows = $stmt->fetchAll();
        if (!is_array($rows)) {
            return [];
        }

        $lista = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $nome = trim((string) ($row['marketplace'] ?? ''));
            if ($nome !== '') {
                $lista[] = $nome;
            }
        }

        return $lista;
    }

    /**
     * @param list<string> ...$listas
     * @return list<string>
     */
    private function mergeMarketplaceOptions(array ...$listas): array
    {
        $porChave = [];
        $temWebContinental = false;
        foreach (array_merge(self::MARKETPLACES_PADRAO, ...$listas) as $nome) {
            $nome = trim($nome);
            if ($nome === '') {
                continue;
            }
            if (ProtheusSqlHelper::isWebContinentalFilter($nome)) {
                $temWebContinental = true;
                continue;
            }
            $porChave[strtoupper($nome)] = $nome;
        }
        if ($temWebContinental) {
            $porChave['WEB CONTINENTAL'] = 'WEB CONTINENTAL';
        }

        $nomes = array_values($porChave);
        usort($nomes, static fn (string $a, string $b): int => strcasecmp($a, $b));

        return $nomes;
    }

    public function listAllPedidos(
        string $filial,
        string $emissaoDe,
        string $emissaoAte,
        string $marketplace = '',
        string $docsCsv = '',
        string $pedidosCsv = '',
        string $cpfCnpj = '',
        string $saidaDe = '',
        string $saidaAte = '',
        string $filtroRomaneio = '',
        string $filtroEdi = '',
        string $filtroSefaz = ''
    ): array {
        $pdo = $this->connectionService->connect();
        $ctx = $this->buildFilterContext(
            $filial,
            $emissaoDe,
            $emissaoAte,
            $marketplace,
            $docsCsv,
            $pedidosCsv,
            $cpfCnpj,
            $saidaDe,
            $saidaAte,
            $filtroRomaneio,
            $filtroEdi,
            $filtroSefaz
        );

        return $this->applyStatusFilters(
            $this->enrichRowsWithStatuses($this->fetchAll($pdo, $ctx)),
            $ctx
        );
    }

    /** @return list<string> */
    public function romaneioFilterOptions(): array
    {
        return ['Sim', 'Não'];
    }

    /** @return list<string> */
    public function ediFilterOptions(): array
    {
        return ['Sim', 'Não', 'Erro', '—'];
    }

    /** @return list<string> */
    public function sefazFilterOptions(): array
    {
        return ['Autorizada', 'Rejeitada', 'Pendente', '—'];
    }

    /**
     * @return array{
     *   rows: list<array<string, mixed>>,
     *   total: int,
     *   page: int,
     *   per_page: int,
     *   total_pages: int,
     *   missing_docs: list<string>,
     *   missing_pedidos: list<string>,
     *   missing_cpfs: list<string>,
     *   missing_pedidos_motivos: array<string, string>
     * }
     */
    public function listPedidos(
        string $filial,
        string $emissaoDe,
        string $emissaoAte,
        int $page = 1,
        int $perPage = 50,
        string $marketplace = '',
        string $docsCsv = '',
        string $pedidosCsv = '',
        string $cpfCnpj = '',
        string $saidaDe = '',
        string $saidaAte = '',
        string $filtroRomaneio = '',
        string $filtroEdi = '',
        string $filtroSefaz = ''
    ): array {
        if (function_exists('set_time_limit') && substr_count($docsCsv, ',') >= 200) {
            set_time_limit(300);
        }

        $page = max(1, $page);
        $perPage = max(10, min(200, $perPage));
        $offset = ($page - 1) * $perPage;

        $pdo = $this->connectionService->connect();
        $this->applyQueryTimeout($pdo);
        $ctx = $this->buildFilterContext(
            $filial,
            $emissaoDe,
            $emissaoAte,
            $marketplace,
            $docsCsv,
            $pedidosCsv,
            $cpfCnpj,
            $saidaDe,
            $saidaAte,
            $filtroRomaneio,
            $filtroEdi,
            $filtroSefaz
        );

        $this->assertPedidoOrDocBatchRequired($ctx);

        if (!empty($ctx['batch_ids'])) {
            return $this->listPedidosBatchFast($pdo, $ctx, $page, $perPage);
        }

        // Periodo + Romaneio/EDI/SEFAZ: filtra no SQL e pagina no banco (evita timeout).
        $total = $this->fetchTotal($pdo, $ctx);
        $rows = $this->fetchPage($pdo, $ctx, $offset, $perPage);

        $foundBatch = ['docs' => [], 'pedidos' => [], 'cpfs' => []];
        if ($this->needsBatchLookup($ctx)) {
            $foundBatch = $this->fetchFoundBatchIdentifiersLite($pdo, $ctx);
        }

        $missingPedidos = ProtheusSqlHelper::missingFromBatch($ctx['pedidos'], $foundBatch['pedidos']);
        $missingCpfs = ProtheusSqlHelper::missingFromBatch($ctx['cpfs'], $foundBatch['cpfs']);

        $totalPages = $total > 0 ? (int) ceil($total / $perPage) : 1;

        return [
            'rows' => $this->enrichRowsWithStatuses($rows),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => $totalPages,
            'missing_docs' => ProtheusSqlHelper::missingFromBatch($ctx['docs'], $foundBatch['docs']),
            'missing_pedidos' => $missingPedidos,
            'missing_cpfs' => $missingCpfs,
            'missing_pedidos_motivos' => $this->diagnoseMissingPedidos($pdo, $ctx, $missingPedidos),
        ];
    }

    /**
     * Filtro por lista (notas/pedidos): uma consulta partindo de SC5 quando ha pedidos.
     *
     * @param array{params: array<string, string>, docs: list<string>, pedidos: list<string>, cpfs: list<string>, saida_filter: bool, batch_ids: bool} $ctx
     * @return array{
     *   rows: list<array<string, mixed>>,
     *   total: int,
     *   page: int,
     *   per_page: int,
     *   total_pages: int,
     *   missing_docs: list<string>,
     *   missing_pedidos: list<string>,
     *   missing_cpfs: list<string>,
     *   missing_pedidos_motivos: array<string, string>
     * }
     */
    private function listPedidosBatchFast(PDO $pdo, array $ctx, int $page, int $perPage): array
    {
        $allRows = $this->fetchBatchRows($pdo, $ctx);
        $foundBatch = $this->needsBatchLookup($ctx)
            ? $this->collectFoundBatchFromResultRows($ctx, $allRows)
            : ['docs' => [], 'pedidos' => [], 'cpfs' => []];

        $allRows = $this->applyStatusFilters($this->enrichRowsWithStatuses($allRows), $ctx);
        $total = count($allRows);
        $offset = ($page - 1) * $perPage;
        $rows = array_slice($allRows, $offset, $perPage);
        $totalPages = $total > 0 ? (int) ceil($total / $perPage) : 1;
        $missingPedidos = ProtheusSqlHelper::missingFromBatch($ctx['pedidos'], $foundBatch['pedidos']);

        return [
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => $totalPages,
            'missing_docs' => ProtheusSqlHelper::missingFromBatch($ctx['docs'], $foundBatch['docs']),
            'missing_pedidos' => $missingPedidos,
            'missing_cpfs' => ProtheusSqlHelper::missingFromBatch($ctx['cpfs'], $foundBatch['cpfs']),
            'missing_pedidos_motivos' => $this->missingPedidosMotivosResumo($pdo, $ctx, $missingPedidos),
        ];
    }

    /**
     * @param array{params: array<string, string>, docs: list<string>, pedidos: list<string>, cpfs: list<string>, saida_filter: bool, batch_ids: bool} $ctx
     * @param list<string> $missingPedidos
     * @return array<string, string>
     */
    private function missingPedidosMotivosResumo(PDO $pdo, array $ctx, array $missingPedidos): array
    {
        if ($missingPedidos === []) {
            return [];
        }

        if (count($ctx['pedidos']) <= self::PEDIDO_FAST_LOOKUP_MAX) {
            return array_fill_keys(
                $missingPedidos,
                'Nao localizado na filial informada (verifique filial e numero do pedido marketplace).'
            );
        }

        return $this->diagnoseMissingPedidos($pdo, $ctx, $missingPedidos);
    }

    /**
     * @param array<string, mixed> $row
     */
    public function rowAlertClass(array $row): string
    {
        $sefaz = ProtheusNfeMonitorService::resolveSefazStatus($row);
        if ($sefaz === 'rejeitada') {
            return 'row-alert-sefaz';
        }

        $romaneio = $this->cellText($row['ROMANEIO'] ?? null);
        $saida = $this->cellText($row['DT_SAIDA'] ?? null);

        if ($romaneio === '') {
            return 'row-alert-romaneio';
        }
        if ($saida === '') {
            return 'row-alert-liberacao';
        }

        return '';
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function enrichRowsWithStatuses(array $rows): array
    {
        $rows = $this->preferRowsWithPedidoMarketplace($rows);
        $rows = array_map(fn (array $row): array => $this->enrichRowWithStatuses($row), $rows);

        return $this->attachDeliveryStatuses($rows);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function enrichRowWithStatuses(array $row): array
    {
        $row['TEM_ROMANEIO'] = $this->resolveTemRomaneioLabel($row);
        $row['TEM_EDI'] = $this->resolveTemEdiLabel($row);
        $row['SEFAZ_STATUS'] = $this->resolveSefazLabel($row);

        return $row;
    }

    /**
     * Ultima ocorrencia EDI (GWD) da nota: status da entrega informado pela transportadora.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function attachDeliveryStatuses(array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }

        try {
            $map = $this->lookupEdiDeliveryStatuses($rows);
        } catch (\Throwable) {
            foreach ($rows as $i => $row) {
                $rows[$i]['STATUS_ENTREGA'] = 'Indisponível';
            }

            return $rows;
        }

        foreach ($rows as $i => $row) {
            $key = $this->deliveryDocKey($row);
            $status = ($key !== '' && isset($map[$key])) ? $map[$key] : null;
            if ($status === null && $key !== '') {
                [$doc, $serie] = array_pad(explode('|', $key, 2), 2, '');
                $loose = ltrim($doc, '0');
                if ($loose !== '' && isset($map[$loose . '|' . $serie])) {
                    $status = $map[$loose . '|' . $serie];
                }
            }
            $rows[$i]['STATUS_ENTREGA'] = $status ?? 'Sem ocorrência';
        }

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, string>
     */
    private function lookupEdiDeliveryStatuses(array $rows): array
    {
        /** @var array<string, array<string, string>> $byFilial */
        $byFilial = [];
        foreach ($rows as $row) {
            $doc = trim($this->rowValue($row, 'F2_DOC'));
            if ($doc === '') {
                continue;
            }
            $filial = trim($this->rowValue($row, 'F2_FILIAL'));
            if ($filial === '') {
                $filial = '0101';
            }
            $byFilial[$filial][$doc] = $doc;
        }
        if ($byFilial === []) {
            return [];
        }

        $pdo = $this->connectionService->connect();
        $this->applyQueryTimeout($pdo);
        /** @var array<string, array{label: string, rank: string}> $best */
        $best = [];
        foreach ($byFilial as $filial => $docs) {
            foreach (array_chunk(array_values($docs), 80) as $chunk) {
                if (!is_array($chunk)) {
                    continue;
                }
                $this->mergeEdiDeliveryChunk($pdo, $best, (string) $filial, $chunk);
            }
        }

        $map = [];
        foreach ($best as $key => $item) {
            $map[$key] = $item['label'];
        }

        return $map;
    }

    /**
     * @param array<string, array{label: string, rank: string}> $best
     * @param list<string> $docs
     */
    private function mergeEdiDeliveryChunk(PDO $pdo, array &$best, string $filial, array $docs): void
    {
        if ($docs === []) {
            return;
        }

        $gwl = ProtheusSqlHelper::tbl('GWL010', 'GWL');
        $bind = [':filial' => $filial];
        $holders = [];
        foreach (array_values($docs) as $i => $doc) {
            $name = ':edi_doc_' . $i;
            $holders[] = $name;
            $bind[$name] = $doc;
        }

        $sql = 'SELECT
    RTRIM(GWL.GWL_NRDC) AS doc,
    RTRIM(GWL.GWL_SERDC) AS serie,
    RTRIM(ISNULL(GWD.GWD_CDTIPO, \'\')) AS cod,
    LTRIM(RTRIM(LEFT(CAST(ISNULL(GWD.GWD_DSOCOR, \'\') AS VARCHAR(300)), 300))) AS descricao,
    RTRIM(ISNULL(GWD.GWD_DTOCOR, \'\')) AS dt,
    RTRIM(ISNULL(GWD.GWD_HROCOR, \'\')) AS hr
FROM ' . $gwl . '
OUTER APPLY (
    SELECT TOP 1 GWD_CDTIPO, GWD_DSOCOR, GWD_DTOCOR, GWD_HROCOR
    FROM GWD010 WITH (NOLOCK)
    WHERE GWD_FILIAL = GWL.GWL_FILIAL
      AND GWD_NROCO = GWL.GWL_NROCO
      AND D_E_L_E_T_ = \' \'
    ORDER BY GWD_DTOCOR DESC, GWD_HROCOR DESC, R_E_C_N_O_ DESC
) GWD
WHERE GWL.GWL_FILIAL = :filial
  AND GWL.D_E_L_E_T_ = \' \'
  AND RTRIM(GWL.GWL_NRDC) IN (' . implode(', ', $holders) . ')';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($bind);
        $found = $stmt->fetchAll();
        if (!is_array($found)) {
            return;
        }

        foreach ($found as $foundRow) {
            if (!is_array($foundRow)) {
                continue;
            }
            $doc = trim((string) ($foundRow['doc'] ?? ''));
            $label = $this->formatEdiDeliveryStatus(
                (string) ($foundRow['descricao'] ?? ''),
                (string) ($foundRow['cod'] ?? ''),
                (string) ($foundRow['dt'] ?? ''),
                (string) ($foundRow['hr'] ?? '')
            );
            if ($doc === '' || $label === '') {
                continue;
            }
            $serie = $this->serieKey((string) ($foundRow['serie'] ?? ''));
            $key = $doc . '|' . $serie;
            $rank = trim((string) ($foundRow['dt'] ?? '')) . ' ' . trim((string) ($foundRow['hr'] ?? ''));
            $this->rememberEdiDelivery($best, $key, $label, $rank);
            $looseDoc = ltrim($doc, '0');
            if ($looseDoc !== '' && $looseDoc !== $doc) {
                $this->rememberEdiDelivery($best, $looseDoc . '|' . $serie, $label, $rank);
            }
        }
    }

    /**
     * @param array<string, array{label: string, rank: string}> $best
     */
    private function rememberEdiDelivery(array &$best, string $key, string $label, string $rank): void
    {
        if ($key === '' || $label === '') {
            return;
        }
        if (!isset($best[$key]) || strcmp($rank, $best[$key]['rank']) > 0) {
            $best[$key] = ['label' => $label, 'rank' => $rank];
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function deliveryDocKey(array $row): string
    {
        $doc = trim($this->rowValue($row, 'F2_DOC'));
        if ($doc === '') {
            return '';
        }

        return $doc . '|' . $this->serieKey($this->rowValue($row, 'F2_SERIE'));
    }

    private function formatEdiDeliveryStatus(string $descricao, string $cod, string $dt, string $hr): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $descricao) ?? '');
        if ($text === '') {
            $cod = trim($cod);
            $text = $cod !== '' ? 'Ocorrência ' . $cod : '';
        }
        if ($text === '') {
            return '';
        }
        if (mb_strlen($text) > 90) {
            $text = rtrim(mb_substr($text, 0, 87)) . '...';
        }
        $when = $this->formatEdiWhen($dt, $hr);
        if ($when !== '') {
            $text .= ' (' . $when . ')';
        }

        return $text;
    }

    private function formatEdiWhen(string $dt, string $hr): string
    {
        $dt = trim($dt);
        $hr = trim($hr);
        $date = '';
        if (preg_match('/^\d{8}$/', $dt)) {
            $date = substr($dt, 6, 2) . '/' . substr($dt, 4, 2) . '/' . substr($dt, 0, 4);
        }
        if ($date === '') {
            return $hr;
        }

        return $hr !== '' ? $date . ' ' . $hr : $date;
    }

    private function serieKey(string $value): string
    {
        $digits = preg_replace('/\D/', '', $value) ?? '';
        if ($digits !== '') {
            $trimmed = ltrim($digits, '0');

            return $trimmed !== '' ? $trimmed : '0';
        }

        return strtoupper(trim($value));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function rowValue(array $row, string $key): string
    {
        if (array_key_exists($key, $row)) {
            return trim((string) $row[$key]);
        }

        $wanted = strtolower($key);
        foreach ($row as $name => $value) {
            if (strtolower((string) $name) === $wanted) {
                return trim((string) $value);
            }
        }

        return '';
    }

    private function deliveryStatusClass(string $label): string
    {
        $n = mb_strtolower($label, 'UTF-8');
        $n = strtr($n, [
            'á' => 'a', 'à' => 'a', 'ã' => 'a', 'â' => 'a',
            'é' => 'e', 'ê' => 'e',
            'í' => 'i',
            'ó' => 'o', 'ô' => 'o', 'õ' => 'o',
            'ú' => 'u',
            'ç' => 'c',
        ]);

        if (
            str_contains($n, 'devolv')
            || str_contains($n, 'recus')
            || str_contains($n, 'extrav')
            || str_contains($n, 'roub')
            || str_contains($n, 'avaria')
            || str_contains($n, 'sinistr')
            || str_contains($n, 'nao entrega')
        ) {
            return 'status-cancelado';
        }
        if (str_contains($n, 'realizada') || str_contains($n, 'entregue')) {
            return 'status-entregue';
        }
        if (
            str_contains($n, 'tentativa')
            || str_contains($n, 'chegada')
            || str_contains($n, 'transit')
            || str_contains($n, 'iniciado')
            || str_contains($n, 'emitido')
            || str_contains($n, 'redespach')
            || str_contains($n, 'coleta')
        ) {
            return 'status-transito';
        }
        if (
            str_contains($n, 'pendent')
            || str_contains($n, 'sem ocorrencia')
            || str_contains($n, 'indispon')
        ) {
            return 'status-pendente';
        }

        return 'status-neutro';
    }


    /**
     * @param array{
     *   filtro_romaneio?: string,
     *   filtro_edi?: string,
     *   filtro_sefaz?: string
     * } $ctx
     */
    private function hasStatusFilters(array $ctx): bool
    {
        return trim((string) ($ctx['filtro_romaneio'] ?? '')) !== ''
            || trim((string) ($ctx['filtro_edi'] ?? '')) !== ''
            || trim((string) ($ctx['filtro_sefaz'] ?? '')) !== '';
    }

    /**
     * Filtra pelas colunas calculadas Romaneio / EDI / SEFAZ (labels da tela).
     *
     * @param list<array<string, mixed>> $rows
     * @param array{
     *   filtro_romaneio?: string,
     *   filtro_edi?: string,
     *   filtro_sefaz?: string
     * } $ctx
     * @return list<array<string, mixed>>
     */
    private function applyStatusFilters(array $rows, array $ctx): array
    {
        $romaneio = trim((string) ($ctx['filtro_romaneio'] ?? ''));
        $edi = trim((string) ($ctx['filtro_edi'] ?? ''));
        $sefaz = trim((string) ($ctx['filtro_sefaz'] ?? ''));
        if ($romaneio === '' && $edi === '' && $sefaz === '') {
            return $rows;
        }

        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (!isset($row['TEM_ROMANEIO'], $row['TEM_EDI'], $row['SEFAZ_STATUS'])) {
                $row = $this->enrichRowWithStatuses($row);
            }
            if ($romaneio !== '' && (string) ($row['TEM_ROMANEIO'] ?? '') !== $romaneio) {
                continue;
            }
            if ($edi !== '' && (string) ($row['TEM_EDI'] ?? '') !== $edi) {
                continue;
            }
            if ($sefaz !== '' && (string) ($row['SEFAZ_STATUS'] ?? '') !== $sefaz) {
                continue;
            }
            $out[] = $row;
        }

        return $out;
    }

    private function normalizeRomaneioFilter(string $value): string
    {
        $value = trim($value);
        if ($value === 'Nao') {
            $value = 'Não';
        }

        return in_array($value, $this->romaneioFilterOptions(), true) ? $value : '';
    }

    private function normalizeEdiFilter(string $value): string
    {
        $value = trim($value);
        if ($value === 'Nao') {
            $value = 'Não';
        }
        if ($value === '-' || strcasecmp($value, 'sem nf') === 0) {
            $value = '—';
        }

        return in_array($value, $this->ediFilterOptions(), true) ? $value : '';
    }

    private function normalizeSefazFilter(string $value): string
    {
        $value = trim($value);
        if ($value === '-' || strcasecmp($value, 'sem nf') === 0) {
            $value = '—';
        }

        return in_array($value, $this->sefazFilterOptions(), true) ? $value : '';
    }

    /**
     * @param array<string, mixed> $row
     */
    private function resolveTemRomaneioLabel(array $row): string
    {
        if (!$this->rowHasNotaFiscal($row)) {
            return '—';
        }

        return trim((string) ($row['ROMANEIO'] ?? '')) !== '' ? 'Sim' : 'Não';
    }

    /**
     * @param array<string, mixed> $row
     */
    private function resolveTemEdiLabel(array $row): string
    {
        if (!$this->rowHasNotaFiscal($row)) {
            return '—';
        }

        $sit = trim((string) ($row['GW1_SITINT'] ?? ''));
        if ($sit === '' || $sit === '0') {
            return 'Não';
        }

        if ($sit === '1' || (is_numeric($sit) && (int) round((float) $sit) === 1)) {
            return 'Sim';
        }

        if ($sit === '2' || (is_numeric($sit) && (int) round((float) $sit) === 2)) {
            return 'Erro';
        }

        return $sit;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function resolveSefazLabel(array $row): string
    {
        if (!$this->rowHasNotaFiscal($row)) {
            return '—';
        }

        return ProtheusNfeMonitorService::formatSefazStatusLabel(
            ProtheusNfeMonitorService::resolveSefazStatus($row)
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function rowHasNotaFiscal(array $row): bool
    {
        $doc = trim((string) ($row['F2_DOC'] ?? ''));

        return $doc !== '' && $doc !== '0';
    }

    private function exportHeaderCell(string $label): string
    {
        $safe = htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return '<style bgcolor="#' . self::COLOR_HEADER . '"><b>' . $safe . '</b></style>';
    }

    /**
     * @param list<string> $missingDocs
     * @param list<string> $missingPedidos
     * @param list<string> $missingCpfs
     * @param array<string, string> $missingPedidosMotivos
     */
    private function attachMissingExportSheet(
        SimpleXLSXGen $xlsx,
        array $missingDocs,
        array $missingPedidos,
        array $missingCpfs = [],
        array $missingPedidosMotivos = []
    ): void {
        if ($missingDocs === [] && $missingPedidos === [] && $missingCpfs === []) {
            return;
        }

        $hasMotivos = $missingPedidosMotivos !== [];
        $header = [
            $this->exportHeaderCell('Tipo'),
            $this->exportHeaderCell('Valor informado'),
        ];
        if ($hasMotivos) {
            $header[] = $this->exportHeaderCell('Motivo');
        }
        $sheet = [$header];

        foreach ($missingDocs as $value) {
            $row = [
                $this->exportMissingCell('Nota'),
                $this->exportMissingCell($value),
            ];
            if ($hasMotivos) {
                $row[] = $this->exportMissingCell('');
            }
            $sheet[] = $row;
        }
        foreach ($missingPedidos as $value) {
            $row = [
                $this->exportMissingCell('Ped. marketplace'),
                $this->exportMissingCell($value),
            ];
            if ($hasMotivos) {
                $row[] = $this->exportMissingCell($missingPedidosMotivos[$value] ?? '');
            }
            $sheet[] = $row;
        }
        foreach ($missingCpfs as $digits) {
            $row = [
                $this->exportMissingCell('CPF/CNPJ'),
                $this->exportMissingCell(self::formatCpfCnpj($digits)),
            ];
            if ($hasMotivos) {
                $row[] = $this->exportMissingCell('');
            }
            $sheet[] = $row;
        }

        $xlsx->addSheet($sheet, 'Nao encontrados');
    }

    private function exportMissingCell(string $value): string
    {
        $safe = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return '<style bgcolor="#' . self::COLOR_MISSING . '" color="#' . self::COLOR_MISSING_TEXT . '"><b>' . $safe . '</b></style>';
    }

    /**
     * @param array<string, mixed> $row
     */
    private function exportDataCell(array $row, string $columnKey, string $value): string
    {
        $alert = $this->rowAlertClass($row);
        $rowColor = match ($alert) {
            'row-alert-romaneio' => self::COLOR_ROW_ROMANEIO,
            'row-alert-liberacao' => self::COLOR_ROW_LIBERACAO,
            default => null,
        };

        $bg = $rowColor;
        $highlightColumn = in_array($columnKey, self::EXPORT_HIGHLIGHT_COLUMNS, true);
        if ($highlightColumn && $value === '' && $rowColor !== null) {
            $bg = match ($alert) {
                'row-alert-romaneio' => self::COLOR_CELL_ROMANEIO_EMPTY,
                'row-alert-liberacao' => self::COLOR_CELL_LIBERACAO_EMPTY,
                default => $rowColor,
            };
        }

        $safe = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        if ($this->isEmptyAlertCell($columnKey, $value)) {
            return '<style color="#DC2626"><b>' . $safe . '</b></style>';
        }

        if ($bg === null) {
            return $safe;
        }

        return '<style bgcolor="#' . $bg . '">' . $safe . '</style>';
    }

    /**
     * Parametros PDO alinhados ao SQL gerado (sqlsrv rejeita binds extras).
     *
     * @param array{params: array<string, string>, docs: list<string>, pedidos: list<string>, cpfs: list<string>, saida_filter: bool, batch_ids: bool} $ctx
     * @return array<string, string>
     */
    private function queryParams(array $ctx, ?string $sql = null): array
    {
        $params = ProtheusSqlHelper::paramsSemMarketplaceSeLike($ctx['params']);
        if (!empty($ctx['batch_ids'])) {
            unset($params[':emissao_de'], $params[':emissao_ate']);
        }

        if ($sql !== null) {
            return ProtheusSqlHelper::paramsForSql($sql, $params);
        }

        return $params;
    }

    /**
     * @param array{params: array<string, string>, docs: list<string>, pedidos: list<string>, cpfs: list<string>, saida_filter: bool, batch_ids: bool} $ctx
     */
    private function fetchTotal(PDO $pdo, array $ctx): int
    {
        $sql = 'SELECT COUNT(1) AS total FROM (' . $this->baseSql($ctx, 'sf2', 'or', $pdo) . ') AS q';
        $stmt = $pdo->prepare($sql);
        if (defined('PDO::SQLSRV_ATTR_QUERY_TIMEOUT')) {
            $stmt->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, self::QUERY_TIMEOUT_SEC);
        }
        $stmt->execute($this->queryParams($ctx, $sql));
        $row = $stmt->fetch();

        return (int) ($row['total'] ?? 0);
    }

    /**
     * @param array{params: array<string, string>, docs: list<string>, pedidos: list<string>, cpfs: list<string>, saida_filter: bool, batch_ids: bool} $ctx
     */
    private function needsBatchLookup(array $ctx): bool
    {
        return $ctx['docs'] !== [] || $ctx['pedidos'] !== [] || $ctx['cpfs'] !== [];
    }

    /**
     * @param array{params: array<string, string>, docs: list<string>, pedidos: list<string>, cpfs: list<string>, saida_filter: bool, batch_ids: bool} $ctx
     * @return array{docs: list<string>, pedidos: list<string>, cpfs: list<string>}
     */
    private function fetchFoundBatchIdentifiersLite(PDO $pdo, array $ctx): array
    {
        $sf2 = ProtheusSqlHelper::tbl('SF2010', 'SF2');
        $sc5 = ProtheusSqlHelper::tbl('SC5010', 'SC5');
        $za4 = ProtheusSqlHelper::tbl('ZA4010', 'ZA4');
        $sa1 = ProtheusSqlHelper::tbl('SA1010', 'SA1');

        $joins = <<<SQL
FROM {$sf2}
INNER JOIN {$sc5}
    ON SC5.C5_FILIAL = SF2.F2_FILIAL
    AND SC5.C5_NOTA = SF2.F2_DOC
    AND SC5.C5_SERIE = SF2.F2_SERIE
    AND SC5.D_E_L_E_T_ = ' '
LEFT JOIN {$za4}
    ON {$this->za4JoinFromSc5Sql($pdo)}
    AND ZA4.D_E_L_E_T_ = ' '
LEFT JOIN {$sa1}
    ON RTRIM(SA1.A1_COD) = RTRIM(SF2.F2_CLIENTE)
    AND RTRIM(SA1.A1_LOJA) = RTRIM(SF2.F2_LOJA)
    AND (
        RTRIM(SA1.A1_FILIAL) = RTRIM(SF2.F2_FILIAL)
        OR RTRIM(ISNULL(SA1.A1_FILIAL, '')) = ''
    )
    AND SA1.D_E_L_E_T_ = ' '
SQL;

        if (!empty($ctx['saida_filter'])) {
            $gw1 = ProtheusSqlHelper::tbl('GW1010', 'GW1');
            $joins .= <<<SQL

LEFT JOIN {$gw1}
    ON GW1.GW1_FILIAL = SF2.F2_FILIAL
    AND GW1.GW1_NRDC = SF2.F2_DOC
    AND GW1.GW1_SERDC = SF2.F2_SERIE
    AND GW1.D_E_L_E_T_ = ' '
SQL;
        }

        $pedmarCol = $this->za4PedmarColumn($pdo);
        $sql = 'SELECT DISTINCT RTRIM(SF2.F2_DOC) AS batch_doc, '
            . 'COALESCE(NULLIF(RTRIM(SC5.C5_PEDMAR), \'\'), NULLIF(RTRIM(ZA4.' . $pedmarCol . '), \'\')) AS batch_ped, '
            . 'RTRIM(SA1.A1_CGC) AS batch_cpf '
            . $joins
            . $this->baseWhereClause($ctx, $pdo);

        $stmt = $pdo->prepare($sql);
        $stmt->execute($this->queryParams($ctx, $sql));
        $rows = $stmt->fetchAll();
        if (!is_array($rows)) {
            return ['docs' => [], 'pedidos' => [], 'cpfs' => []];
        }

        return $this->collectFoundBatchFromRows($ctx, $rows);
    }

    /**
     * @param array{docs: list<string>, pedidos: list<string>, cpfs: list<string>} $ctx
     * @param list<array<string, mixed>> $rows
     * @return array{docs: list<string>, pedidos: list<string>, cpfs: list<string>}
     */
    private function collectFoundBatchFromRows(array $ctx, array $rows): array
    {
        $foundDocs = [];
        $foundPedidos = [];
        $foundCpfs = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            if ($ctx['docs'] !== []) {
                $doc = trim((string) ($row['batch_doc'] ?? ''));
                if ($doc !== '') {
                    $foundDocs[strtoupper($doc)] = $doc;
                }
            }
            if ($ctx['pedidos'] !== []) {
                $ped = trim((string) ($row['batch_ped'] ?? ''));
                if ($ped !== '') {
                    $foundPedidos[strtoupper($ped)] = $ped;
                }
            }
            if ($ctx['cpfs'] !== []) {
                $cpfDigits = preg_replace('/\D/', '', (string) ($row['batch_cpf'] ?? ''));
                if ($cpfDigits !== '') {
                    foreach ($ctx['cpfs'] as $requested) {
                        if ($requested !== '' && str_contains($cpfDigits, $requested)) {
                            $foundCpfs[$requested] = $requested;
                        }
                    }
                }
            }
        }

        return [
            'docs' => array_values($foundDocs),
            'pedidos' => array_values($foundPedidos),
            'cpfs' => array_values($foundCpfs),
        ];
    }

    /**
     * @param array{params: array<string, string>, docs: list<string>, pedidos: list<string>, cpfs: list<string>, saida_filter: bool, batch_ids: bool} $ctx
     * @return list<array<string, mixed>>
     */
    private function fetchPage(PDO $pdo, array $ctx, int $offset, int $limit): array
    {
        $sql = $this->baseSql($ctx, 'sf2', 'or', $pdo)
            . ' ORDER BY SF2.F2_EMISSAO DESC, SF2.F2_DOC, SF2.F2_SERIE'
            . ' OFFSET :offset ROWS FETCH NEXT :limit ROWS ONLY';
        $bind = $this->queryParams($ctx, $sql);

        $stmt = $pdo->prepare($sql);
        if (defined('PDO::SQLSRV_ATTR_QUERY_TIMEOUT')) {
            $stmt->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, self::QUERY_TIMEOUT_SEC);
        }
        foreach ($bind as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        $rows = $stmt->fetchAll();

        return is_array($rows) ? $rows : [];
    }

    /**
     * @param array{params: array<string, string>, docs: list<string>, pedidos: list<string>, cpfs: list<string>, saida_filter: bool, batch_ids: bool} $ctx
     * @return list<array<string, mixed>>
     */
    private function fetchAll(PDO $pdo, array $ctx): array
    {
        $sql = $this->baseSql($ctx, 'sf2', 'or', $pdo)
            . ' ORDER BY SF2.F2_EMISSAO DESC, SF2.F2_DOC, SF2.F2_SERIE';

        $stmt = $pdo->prepare($sql);
        if (defined('PDO::SQLSRV_ATTR_QUERY_TIMEOUT')) {
            $stmt->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, self::QUERY_TIMEOUT_SEC);
        }
        $stmt->execute($this->queryParams($ctx, $sql));
        $rows = $stmt->fetchAll();

        return is_array($rows) ? $rows : [];
    }

    /**
     * @param array{params: array<string, string>, docs: list<string>, pedidos: list<string>, cpfs: list<string>, saida_filter: bool, batch_ids: bool} $ctx
     * @return list<array<string, mixed>>
     */
    private function fetchAllBatch(PDO $pdo, array $ctx, string $joinLead = 'sf2', string $pedidosFilter = 'or'): array
    {
        $sql = $this->baseSql($ctx, $joinLead, $pedidosFilter, $pdo)
            . ' ORDER BY SF2.F2_EMISSAO DESC, SF2.F2_DOC, SF2.F2_SERIE';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($this->queryParams($ctx, $sql));
        $rows = $stmt->fetchAll();

        return is_array($rows) ? $rows : [];
    }

    /**
     * Lote (notas/pedidos): localiza chaves NF leves e enriquece so as linhas encontradas.
     *
     * @param array{params: array<string, string>, docs: list<string>, pedidos: list<string>, cpfs: list<string>, saida_filter: bool, batch_ids: bool} $ctx
     * @return list<array<string, mixed>>
     */
    private function fetchBatchRows(PDO $pdo, array $ctx): array
    {
        if ($ctx['pedidos'] !== []) {
            return $this->fetchBatchRowsForPedidos($pdo, $ctx);
        }

        $keys = $this->resolveDocBatchKeys($pdo, $ctx);
        if ($keys === []) {
            return [];
        }

        return $this->fetchEnrichedByNfKeys($pdo, $ctx, $keys);
    }

    /**
     * @param array{params: array<string, string>, docs: list<string>, pedidos: list<string>, cpfs: list<string>, saida_filter: bool, batch_ids: bool} $ctx
     * @return list<array<string, mixed>>
     */
    private function fetchBatchRowsForPedidos(PDO $pdo, array $ctx): array
    {
        if (count($ctx['pedidos']) <= self::PEDIDO_FAST_LOOKUP_MAX) {
            return $this->fetchBatchRowsForPedidosFast($pdo, $ctx);
        }

        $requested = $ctx['pedidos'];
        $keys = $this->resolvePedidoBatchKeys($pdo, $ctx);
        $rows = $keys === [] ? [] : $this->fetchEnrichedByNfKeys($pdo, $ctx, $keys);
        $rows = $this->filterRowsToRequestedPedidos($rows, $requested);

        $foundPedidos = array_merge(
            $this->pedidosFromResolvedKeys($keys),
            $this->pedidosFromResultRows($rows)
        );
        $stillMissing = ProtheusSqlHelper::missingFromBatch($requested, $foundPedidos);
        if ($stillMissing !== []) {
            $semNf = $this->fetchPedidosSemNfRows($pdo, $ctx, $stillMissing);
            $rows = array_merge($semNf, $rows);
        }

        return $this->dedupeMonitorRows($rows);
    }

    /**
     * Poucos pedidos: 1 leitura SC5 + enrich so das NFs encontradas (sem EXISTS/ZA4 pesado).
     *
     * @param array{params: array<string, string>, docs: list<string>, pedidos: list<string>, cpfs: list<string>, saida_filter: bool, batch_ids: bool} $ctx
     * @return list<array<string, mixed>>
     */
    private function fetchBatchRowsForPedidosFast(PDO $pdo, array $ctx): array
    {
        $requested = $ctx['pedidos'];
        $pedMatch = $this->pedidoLookupMatchClause('SC5.C5_PEDMAR', $requested, 'pf');
        $params = array_merge([':filial' => $ctx['params'][':filial']], $pedMatch['params']);
        $sc5 = ProtheusSqlHelper::tbl('SC5010', 'SC5');
        $top = min(120, max(10, count($requested) * 3));
        $pedmarCol = $this->za4PedmarColumn($pdo);
        $za4Apply = $this->za4OuterApplyFromSc5Sql($pdo, $pedmarCol);

        $sql = 'SELECT TOP ' . $top . '
    RTRIM(SC5.C5_FILIAL) AS filial,
    RTRIM(SC5.C5_NOTA) AS doc,
    RTRIM(SC5.C5_SERIE) AS serie,
    RTRIM(SC5.C5_PEDMAR) AS pedmar,
    SC5.C5_NUM AS ped_interno,
    SC5.C5_ZMAKET AS marketplace,
    RTRIM(SC5.C5_ZIDLEX) AS ID_HUB,
    ' . $this->sc5DataAprovacaoSelectSql(
            $pdo,
            'DT_APROVACAO',
            true,
            $za4Apply['aprov_select'] ?? null
        ) . ',
    SC5.C5_CLIENTE AS cliente,
    SC5.C5_LOJACLI AS loja,
    ' . $this->sc5ValorSelectSql($pdo) . ',
    RTRIM(ISNULL(SC5.C5_TRANSP, \'\')) AS transp,
    RTRIM(ISNULL(T.A4_NOME, \'\')) AS TRANSP_NOME,
    RTRIM(ISNULL(C.A1_NOME, \'\')) AS RAZAO_SOCIAL
FROM ' . $sc5 . '
' . $this->sa1OuterApplyFromSc5Sql() . '
' . $this->sa4OuterApplyFromSc5Sql() . '
' . $za4Apply['sql'] . '
WHERE SC5.C5_FILIAL = :filial
    AND SC5.D_E_L_E_T_ = \' \'
    AND ' . $pedMatch['sql'] . '
ORDER BY SC5.C5_NUM DESC';

        $sc5Rows = $this->executeQuery($pdo, $sql, $params, $top);
        $keys = [];
        $semNfRows = [];
        foreach ($sc5Rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $ped = trim((string) ($row['pedmar'] ?? ''));
            if ($ped === '' || !$this->pedidoMatchesRequested($ped, $requested)) {
                continue;
            }
            $doc = trim((string) ($row['doc'] ?? ''));
            if ($doc === '' || $doc === '0') {
                $semNfRows[] = $this->monitorRowFromSc5Lite($row);
                continue;
            }
            $keys[] = [
                'filial' => trim((string) ($row['filial'] ?? '')),
                'doc' => $doc,
                'serie' => trim((string) ($row['serie'] ?? '')),
                'pedmar' => $ped,
            ];
        }

        $keys = $this->normalizeNfKeys($keys, true);
        $rows = $keys === [] ? [] : $this->fetchEnrichedByNfKeys($pdo, $ctx, $keys);
        $rows = $this->filterRowsToRequestedPedidos($rows, $requested);
        $rows = array_merge($semNfRows, $rows);

        $foundPedidos = $this->pedidosFromResultRows($rows);
        $stillMissing = ProtheusSqlHelper::missingFromBatch($requested, $foundPedidos);
        if ($stillMissing !== []) {
            $za4Keys = $this->resolvePedidoKeysFromZa4($pdo, $ctx, $stillMissing);
            if ($za4Keys !== []) {
                $extra = $this->fetchEnrichedByNfKeys($pdo, $ctx, $za4Keys);
                $rows = array_merge($rows, $this->filterRowsToRequestedPedidos($extra, $stillMissing));
            }
        }

        return $this->dedupeMonitorRows($rows);
    }

    /**
     * @param list<string> $requestedPedidos
     * @return array{sql: string, params: array<string, string>}
     */
    private function pedidoLookupMatchClause(string $column, array $requestedPedidos, string $prefix): array
    {
        if (count($requestedPedidos) <= self::PEDIDO_FAST_LOOKUP_MAX) {
            return ProtheusSqlHelper::pedidoMarketplaceMatchFast($column, $requestedPedidos, $prefix);
        }

        return ProtheusSqlHelper::pedidoMarketplaceMatchClause($column, $requestedPedidos, $prefix);
    }

    /**
     * @param list<string> $requestedPedidos
     */
    private function pedidoMatchesRequested(string $ped, array $requestedPedidos): bool
    {
        $key = $this->normalizePedidoMarketplaceKey($ped);
        if ($key === '') {
            return false;
        }
        foreach ($requestedPedidos as $requested) {
            if ($this->normalizePedidoMarketplaceKey($requested) === $key) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function monitorRowFromSc5Lite(array $row): array
    {
        return [
            'F2_FILIAL' => $row['filial'] ?? '',
            'F2_DOC' => '',
            'F2_SERIE' => '',
            'F2_CHVNFE' => '',
            'F2_FIMP' => '',
            'CPF_CNPJ' => '',
            'F2_EMISSAO' => '',
            'F2_VALBRUT' => $row['valbrut'] ?? null,
            'ROMANEIO' => '',
            'DT_SAIDA' => '',
            'HR_SAIDA' => '',
            'TRANSP_COD' => $row['transp'] ?? '',
            'TRANSP_NOME' => trim((string) ($row['TRANSP_NOME'] ?? $row['transp_nome'] ?? '')),
            'PED_Marketplace' => trim((string) ($row['pedmar'] ?? '')),
            'DT_APROVACAO' => $row['DT_APROVACAO'] ?? '',
            'RAZAO_SOCIAL' => trim((string) ($row['RAZAO_SOCIAL'] ?? '')),
            'ID_HUB' => trim((string) ($row['ID_HUB'] ?? $row['idlexos'] ?? '')),
            'Marketplace' => $row['marketplace'] ?? '',
            'PED_INTERNO' => $row['ped_interno'] ?? '',
            'F2_CLIENTE' => $row['cliente'] ?? '',
            'F2_LOJA' => $row['loja'] ?? '',
            'GW1_SITINT' => '',
        ];
    }

    /**
     * @param array{params: array<string, string>, docs: list<string>, pedidos: list<string>, cpfs: list<string>, saida_filter: bool, batch_ids: bool} $ctx
     * @return list<array{filial: string, doc: string, serie: string}>
     */
    private function resolveDocBatchKeys(PDO $pdo, array $ctx): array
    {
        $docs = $ctx['docs'];
        if ($docs === []) {
            return [];
        }

        $sf2 = ProtheusSqlHelper::tbl('SF2010', 'SF2');
        $docMatch = ProtheusSqlHelper::batchRtrimInClause('SF2.F2_DOC', $docs, 'doc');
        $params = array_merge([':filial' => $ctx['params'][':filial']], $docMatch['params']);

        $sql = 'SELECT RTRIM(SF2.F2_FILIAL) AS filial, RTRIM(SF2.F2_DOC) AS doc, RTRIM(SF2.F2_SERIE) AS serie
FROM ' . $sf2 . '
WHERE SF2.F2_FILIAL = :filial
    AND SF2.D_E_L_E_T_ = \' \'
    AND ' . $docMatch['sql'];

        return $this->normalizeNfKeys($this->executeQuery($pdo, $sql, $params, self::MAX_NF_KEY_ROWS));
    }

    /**
     * @param array{params: array<string, string>, docs: list<string>, pedidos: list<string>, cpfs: list<string>, saida_filter: bool, batch_ids: bool} $ctx
     * @return list<array{filial: string, doc: string, serie: string}>
     */
    private function resolvePedidoBatchKeys(PDO $pdo, array $ctx): array
    {
        $keys = $this->resolvePedidoKeysFromSc5($pdo, $ctx);
        $foundPedidos = $this->pedidosFromResolvedKeys($keys);
        $missingPedidos = ProtheusSqlHelper::missingFromBatch($ctx['pedidos'], $foundPedidos);
        if ($missingPedidos !== []) {
            $keys = $this->mergeNfKeys($keys, $this->resolvePedidoKeysFromZa4($pdo, $ctx, $missingPedidos));
        }

        return $keys;
    }

    /**
     * @param array{params: array<string, string>, docs: list<string>, pedidos: list<string>, cpfs: list<string>, saida_filter: bool, batch_ids: bool} $ctx
     * @return list<array{filial: string, doc: string, serie: string, pedmar: string}>
     */
    private function resolvePedidoKeysFromSc5(PDO $pdo, array $ctx): array
    {
        $pedidos = $ctx['pedidos'];
        if ($pedidos === []) {
            return [];
        }

        $sc5 = ProtheusSqlHelper::tbl('SC5010', 'SC5');
        $pedMatch = $this->pedidoLookupMatchClause('SC5.C5_PEDMAR', $pedidos, 'ped');
        $params = array_merge([':filial' => $ctx['params'][':filial']], $pedMatch['params']);

        $sql = 'SELECT TOP 200
    RTRIM(SC5.C5_FILIAL) AS filial,
    RTRIM(SC5.C5_NOTA) AS doc,
    RTRIM(SC5.C5_SERIE) AS serie,
    RTRIM(SC5.C5_PEDMAR) AS pedmar
FROM ' . $sc5 . '
WHERE SC5.C5_FILIAL = :filial
    AND SC5.D_E_L_E_T_ = \' \'
    AND ' . $pedMatch['sql'] . '
    AND RTRIM(ISNULL(SC5.C5_NOTA, \'\')) NOT IN (\'\', \'0\')';

        return $this->normalizeNfKeys($this->executeQuery($pdo, $sql, $params), true);
    }

    /**
     * @param array{params: array<string, string>, docs: list<string>, pedidos: list<string>, cpfs: list<string>, saida_filter: bool, batch_ids: bool} $ctx
     * @param list<string> $pedidosSubset
     * @return list<array{filial: string, doc: string, serie: string, pedmar: string}>
     */
    private function resolvePedidoKeysFromZa4(PDO $pdo, array $ctx, array $pedidosSubset): array
    {
        if ($pedidosSubset === []) {
            return [];
        }

        $sc5 = ProtheusSqlHelper::tbl('SC5010', 'SC5');
        $za4 = ProtheusSqlHelper::tbl('ZA4010', 'ZA4');
        $pedmarCol = $this->za4PedmarColumn($pdo);
        $za4Join = $this->za4JoinFromSc5Sql($pdo);
        $pedMatch = $this->pedidoLookupMatchClause('ZA4.' . $pedmarCol, array_values($pedidosSubset), 'zped');
        $params = array_merge([':filial' => $ctx['params'][':filial']], $pedMatch['params']);

        $sql = 'SELECT TOP 200
    RTRIM(SC5.C5_FILIAL) AS filial,
    RTRIM(SC5.C5_NOTA) AS doc,
    RTRIM(SC5.C5_SERIE) AS serie,
    RTRIM(ZA4.' . $pedmarCol . ') AS pedmar
FROM ' . $za4 . '
INNER JOIN ' . $sc5 . '
    ON ' . $za4Join . '
    AND SC5.D_E_L_E_T_ = \' \'
WHERE ZA4.ZA4_FILIAL = :filial
    AND ZA4.D_E_L_E_T_ = \' \'
    AND ' . $pedMatch['sql'] . '
    AND RTRIM(ISNULL(SC5.C5_NOTA, \'\')) NOT IN (\'\', \'0\')';

        return $this->normalizeNfKeys($this->executeQuery($pdo, $sql, $params), true);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{filial: string, doc: string, serie: string, pedmar?: string}>
     */
    private function normalizeNfKeys(array $rows, bool $withPedmar = false): array
    {
        $keys = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $filial = trim((string) ($row['filial'] ?? ''));
            $doc = trim((string) ($row['doc'] ?? ''));
            $serie = trim((string) ($row['serie'] ?? ''));
            if ($filial === '' || $doc === '' || $doc === '0') {
                continue;
            }
            $dedupe = strtoupper($filial) . '|' . strtoupper($doc) . '|' . strtoupper($serie);
            if (isset($keys[$dedupe])) {
                continue;
            }
            $entry = ['filial' => $filial, 'doc' => $doc, 'serie' => $serie];
            if ($withPedmar) {
                $entry['pedmar'] = trim((string) ($row['pedmar'] ?? ''));
            }
            $keys[$dedupe] = $entry;
        }

        return array_values($keys);
    }

    /**
     * @param list<array{filial: string, doc: string, serie: string, pedmar?: string}> $primary
     * @param list<array{filial: string, doc: string, serie: string, pedmar?: string}> $extra
     * @return list<array{filial: string, doc: string, serie: string, pedmar?: string}>
     */
    private function mergeNfKeys(array $primary, array $extra): array
    {
        $merged = [];
        foreach ([$primary, $extra] as $set) {
            foreach ($set as $key) {
                $dedupe = strtoupper($key['filial']) . '|' . strtoupper($key['doc']) . '|' . strtoupper($key['serie']);
                if (!isset($merged[$dedupe])) {
                    $merged[$dedupe] = $key;
                }
            }
        }

        return array_values($merged);
    }

    /**
     * @param list<array{filial: string, doc: string, serie: string, pedmar?: string}> $keys
     * @return list<string>
     */
    private function pedidosFromResolvedKeys(array $keys): array
    {
        $found = [];
        foreach ($keys as $key) {
            $ped = trim((string) ($key['pedmar'] ?? ''));
            if ($ped !== '') {
                $found[strtoupper($ped)] = $ped;
            }
        }

        return array_values($found);
    }

    /**
     * @param list<array{filial: string, doc: string, serie: string}> $keys
     * @param array{params: array<string, string>, docs: list<string>, pedidos: list<string>, cpfs: list<string>, saida_filter: bool, batch_ids: bool} $ctx
     * @return list<array<string, mixed>>
     */
    private function fetchEnrichedByNfKeys(PDO $pdo, array $ctx, array $keys): array
    {
        $rows = [];
        foreach (array_chunk($keys, self::NF_ENRICH_CHUNK) as $chunk) {
            if ($chunk === []) {
                continue;
            }
            $rows = array_merge($rows, $this->fetchEnrichedNfChunk($pdo, $ctx, $chunk));
        }

        $rows = $this->dedupeEnrichedRowsByNf($rows);
        if ($ctx['pedidos'] !== []) {
            $rows = $this->filterRowsToRequestedPedidos($rows, $ctx['pedidos']);
        }

        return $rows;
    }

    /**
     * @param list<array{filial: string, doc: string, serie: string}> $keys
     * @param array{params: array<string, string>, docs: list<string>, pedidos: list<string>, cpfs: list<string>, saida_filter: bool, batch_ids: bool} $ctx
     * @return list<array<string, mixed>>
     */
    private function fetchEnrichedNfChunk(PDO $pdo, array $ctx, array $keys): array
    {
        $sf2 = ProtheusSqlHelper::tbl('SF2010', 'SF2');
        $sc5 = ProtheusSqlHelper::tbl('SC5010', 'SC5');
        $pedmarCol = $this->za4PedmarColumn($pdo);
        $za4Apply = $this->za4OuterApplyFromSc5Sql($pdo, $pedmarCol);

        $bind = $ctx['params'];
        $keyClause = [];
        foreach ($keys as $i => $key) {
            $bind[':nk_f_' . $i] = $key['filial'];
            $bind[':nk_d_' . $i] = $key['doc'];
            $bind[':nk_s_' . $i] = $key['serie'];
            $keyClause[] = '(SF2.F2_FILIAL = :nk_f_' . $i
                . ' AND SF2.F2_DOC = :nk_d_' . $i
                . ' AND SF2.F2_SERIE = :nk_s_' . $i . ')';
        }

        $sql = 'SELECT
    SF2.F2_FILIAL,
    SF2.F2_DOC,
    SF2.F2_SERIE,
    RTRIM(ISNULL(SF2.F2_CHVNFE, \'\')) AS F2_CHVNFE,
    RTRIM(ISNULL(SF2.F2_FIMP, \'\')) AS F2_FIMP,
    RTRIM(ISNULL(SA1.A1_CGC, \'\')) AS CPF_CNPJ,
    SUBSTRING(SF2.F2_EMISSAO, 7, 2) + \'/\' +
        SUBSTRING(SF2.F2_EMISSAO, 5, 2) + \'/\' +
        SUBSTRING(SF2.F2_EMISSAO, 1, 4) AS F2_EMISSAO,
    SF2.F2_VALBRUT,
    RTRIM(ISNULL(GW1.GW1_NRROM, \'\')) AS ROMANEIO,
    CASE
        WHEN RTRIM(ISNULL(GW1.GW1_DTSAI, \'\')) = \'\' THEN \'\'
        ELSE SUBSTRING(GW1.GW1_DTSAI, 7, 2) + \'/\' +
            SUBSTRING(GW1.GW1_DTSAI, 5, 2) + \'/\' +
            SUBSTRING(GW1.GW1_DTSAI, 1, 4)
    END AS DT_SAIDA,
    RTRIM(ISNULL(GW1.GW1_HRSAI, \'\')) AS HR_SAIDA,
    RTRIM(' . $this->transpCodExprSql() . ') AS TRANSP_COD,
    RTRIM(ISNULL(SA4.A4_NOME, \'\')) AS TRANSP_NOME,
    RTRIM(ISNULL(SC5.C5_PEDMAR, \'\')) AS C5_PEDMAR,
    ' . $za4Apply['pedmar_select'] . ' AS PED_Marketplace,
    ' . $this->sc5DataAprovacaoSelectSql(
            $pdo,
            'DT_APROVACAO',
            true,
            $za4Apply['aprov_select'] ?? null
        ) . ',
    RTRIM(ISNULL(SA1.A1_NOME, \'\')) AS RAZAO_SOCIAL,
    ' . $this->idHubSelectSql($pdo) . ',
    SC5.C5_ZMAKET AS Marketplace,
    SC5.C5_NUM AS PED_INTERNO,
    SF2.F2_CLIENTE,
    SF2.F2_LOJA,
    GW1.GW1_SITINT
FROM ' . $sf2 . '
INNER JOIN ' . $sc5 . '
    ON SC5.C5_FILIAL = SF2.F2_FILIAL
    AND SC5.C5_NOTA = SF2.F2_DOC
    AND SC5.C5_SERIE = SF2.F2_SERIE
    AND SC5.D_E_L_E_T_ = \' \'
' . $za4Apply['sql'] . '
' . $this->gw1OuterApplySql() . '
' . $this->sa1OuterApplySql() . '
' . $this->sa4OuterApplySql() . '
WHERE SF2.D_E_L_E_T_ = \' \'
    AND (' . implode(' OR ', $keyClause) . ')'
            . $this->appendEnrichFilters($ctx, $pdo)
            . ' ORDER BY SF2.F2_EMISSAO DESC, SF2.F2_DOC, SF2.F2_SERIE';

        $maxRows = max(50, count($keys) * 6);

        return $this->executeQuery($pdo, $sql, ProtheusSqlHelper::paramsForSql($sql, $bind), $maxRows);
    }

    /**
     * Pedido localizado no SC5 mas ainda sem NF emitida (como na tela de Pedidos de Venda do Protheus).
     *
     * @param array{params: array<string, string>, docs: list<string>, pedidos: list<string>, cpfs: list<string>, saida_filter: bool, batch_ids: bool} $ctx
     * @param list<string> $pedidos
     * @return list<array<string, mixed>>
     */
    private function fetchPedidosSemNfRows(PDO $pdo, array $ctx, array $pedidos): array
    {
        if ($pedidos === []) {
            return [];
        }

        $sc5 = ProtheusSqlHelper::tbl('SC5010', 'SC5');
        $pedMatch = $this->pedidoLookupMatchClause('SC5.C5_PEDMAR', $pedidos, 'snf');
        $params = array_merge([':filial' => $ctx['params'][':filial']], $pedMatch['params']);
        $top = min(80, max(5, count($pedidos) * 2));
        $pedmarCol = $this->za4PedmarColumn($pdo);
        $za4Apply = $this->za4OuterApplyFromSc5Sql($pdo, $pedmarCol);

        $sql = 'SELECT TOP ' . $top . '
    RTRIM(SC5.C5_FILIAL) AS filial,
    RTRIM(SC5.C5_PEDMAR) AS pedmar,
    SC5.C5_NUM AS ped_interno,
    SC5.C5_ZMAKET AS marketplace,
    RTRIM(SC5.C5_ZIDLEX) AS ID_HUB,
    ' . $this->sc5DataAprovacaoSelectSql(
            $pdo,
            'DT_APROVACAO',
            true,
            $za4Apply['aprov_select'] ?? null
        ) . ',
    SC5.C5_CLIENTE AS cliente,
    SC5.C5_LOJACLI AS loja,
    ' . $this->sc5ValorSelectSql($pdo) . ',
    RTRIM(ISNULL(SC5.C5_TRANSP, \'\')) AS transp,
    RTRIM(ISNULL(T.A4_NOME, \'\')) AS TRANSP_NOME,
    RTRIM(ISNULL(C.A1_NOME, \'\')) AS RAZAO_SOCIAL
FROM ' . $sc5 . '
' . $this->sa1OuterApplyFromSc5Sql() . '
' . $this->sa4OuterApplyFromSc5Sql() . '
' . $za4Apply['sql'] . '
WHERE SC5.C5_FILIAL = :filial
    AND SC5.D_E_L_E_T_ = \' \'
    AND ' . $pedMatch['sql'] . '
    AND RTRIM(ISNULL(SC5.C5_NOTA, \'\')) IN (\'\', \'0\')
ORDER BY SC5.C5_NUM DESC';

        $rows = [];
        foreach ($this->executeQuery($pdo, $sql, $params, $top) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $ped = trim((string) ($row['pedmar'] ?? ''));
            if ($ped === '' || !$this->pedidoMatchesRequested($ped, $pedidos)) {
                continue;
            }
            $rows[] = $this->monitorRowFromSc5Lite($row);
        }

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<string> $requestedPedidos
     * @return list<array<string, mixed>>
     */
    private function filterRowsToRequestedPedidos(array $rows, array $requestedPedidos): array
    {
        if ($requestedPedidos === []) {
            return $rows;
        }

        $wanted = [];
        foreach ($requestedPedidos as $ped) {
            $key = $this->normalizePedidoMarketplaceKey($ped);
            if ($key !== '') {
                $wanted[$key] = true;
            }
        }

        if ($wanted === []) {
            return $rows;
        }

        $filtered = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $ped = $this->normalizePedidoMarketplaceKey((string) ($row['PED_Marketplace'] ?? ''));
            if ($ped !== '' && isset($wanted[$ped])) {
                $filtered[] = $row;
            }
        }

        return $filtered;
    }

    private function normalizePedidoMarketplaceKey(string $value): string
    {
        return strtoupper(trim($value));
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private function pedidosFromResultRows(array $rows): array
    {
        $found = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $ped = trim((string) ($row['PED_Marketplace'] ?? ''));
            if ($ped !== '') {
                $found[strtoupper($ped)] = $ped;
            }
        }

        return array_values($found);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function dedupeMonitorRows(array $rows): array
    {
        $byKey = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $doc = trim((string) ($row['F2_DOC'] ?? ''));
            if ($doc === '' || $doc === '0') {
                $key = 'SC5|'
                    . strtoupper(trim((string) ($row['F2_FILIAL'] ?? '')))
                    . '|' . strtoupper(trim((string) ($row['PED_Marketplace'] ?? '')))
                    . '|' . trim((string) ($row['PED_INTERNO'] ?? ''));
            } else {
                $key = 'NF|'
                    . strtoupper(trim((string) ($row['F2_FILIAL'] ?? '')))
                    . '|' . strtoupper($doc)
                    . '|' . strtoupper(trim((string) ($row['F2_SERIE'] ?? '')));
            }
            if (!isset($byKey[$key]) || $this->enrichedRowRank($row) > $this->enrichedRowRank($byKey[$key])) {
                $byKey[$key] = $row;
            }
        }

        return array_values($byKey);
    }

    private function gw1OuterApplySql(): string
    {
        $gw1 = ProtheusSqlHelper::tbl('GW1010', 'G');

        return 'OUTER APPLY (
    SELECT TOP 1
        G.GW1_NRROM,
        G.GW1_DTSAI,
        G.GW1_HRSAI,
        G.GW1_SITINT
    FROM ' . $gw1 . '
    WHERE G.GW1_FILIAL = SF2.F2_FILIAL
        AND G.GW1_NRDC = SF2.F2_DOC
        AND G.GW1_SERDC = SF2.F2_SERIE
        AND G.D_E_L_E_T_ = \' \'
    ORDER BY G.GW1_DTSAI DESC, G.GW1_NRROM DESC
) GW1';
    }

    private function sa1OuterApplySql(): string
    {
        $sa1 = ProtheusSqlHelper::tbl('SA1010', 'C');

        return 'OUTER APPLY (
    SELECT TOP 1
        RTRIM(C.A1_CGC) AS A1_CGC,
        RTRIM(C.A1_NOME) AS A1_NOME
    FROM ' . $sa1 . '
    WHERE RTRIM(C.A1_COD) = RTRIM(SF2.F2_CLIENTE)
        AND RTRIM(C.A1_LOJA) = RTRIM(SF2.F2_LOJA)
        AND (
            RTRIM(C.A1_FILIAL) = RTRIM(SF2.F2_FILIAL)
            OR RTRIM(ISNULL(C.A1_FILIAL, \'\')) = \'\'
        )
        AND C.D_E_L_E_T_ = \' \'
    ORDER BY CASE WHEN RTRIM(C.A1_FILIAL) = RTRIM(SF2.F2_FILIAL) THEN 0 ELSE 1 END
) SA1';
    }

    private function sa1OuterApplyFromSc5Sql(): string
    {
        $sa1 = ProtheusSqlHelper::tbl('SA1010', 'C');

        return 'OUTER APPLY (
    SELECT TOP 1 RTRIM(C.A1_NOME) AS A1_NOME
    FROM ' . $sa1 . '
    WHERE RTRIM(C.A1_COD) = RTRIM(SC5.C5_CLIENTE)
        AND RTRIM(C.A1_LOJA) = RTRIM(SC5.C5_LOJACLI)
        AND (
            RTRIM(C.A1_FILIAL) = RTRIM(SC5.C5_FILIAL)
            OR RTRIM(ISNULL(C.A1_FILIAL, \'\')) = \'\'
        )
        AND C.D_E_L_E_T_ = \' \'
    ORDER BY CASE WHEN RTRIM(C.A1_FILIAL) = RTRIM(SC5.C5_FILIAL) THEN 0 ELSE 1 END
) C';
    }

    private function transpCodExprSql(string $nfAlias = 'SF2', string $sc5Alias = 'SC5'): string
    {
        return 'COALESCE(NULLIF(RTRIM(' . $nfAlias . '.F2_TRANSP), \'\'), NULLIF(RTRIM(' . $sc5Alias . '.C5_TRANSP), \'\'))';
    }

    private function sa4MatchWhereSql(string $codExpr, string $filialExpr, string $alias = 'T'): string
    {
        return '('
            . 'RTRIM(' . $alias . '.A4_COD) = RTRIM(' . $codExpr . ')'
            . ' OR RIGHT(REPLICATE(\'0\', 6) + RTRIM(' . $alias . '.A4_COD), 6) = RIGHT(REPLICATE(\'0\', 6) + RTRIM(' . $codExpr . '), 6)'
            . ')'
            . ' AND ' . $alias . '.D_E_L_E_T_ = \' \''
            . ' AND ('
            . 'RTRIM(' . $alias . '.A4_FILIAL) = RTRIM(' . $filialExpr . ')'
            . ' OR RTRIM(ISNULL(' . $alias . '.A4_FILIAL, \'\')) = \'\''
            . ')';
    }

    private function sa4OuterApplySql(): string
    {
        $sa4 = ProtheusSqlHelper::tbl('SA4010', 'T');
        $cod = $this->transpCodExprSql();

        return 'OUTER APPLY (
    SELECT TOP 1 RTRIM(T.A4_NOME) AS A4_NOME
    FROM ' . $sa4 . '
    WHERE ' . $this->sa4MatchWhereSql($cod, 'SF2.F2_FILIAL', 'T') . '
    ORDER BY CASE WHEN RTRIM(T.A4_FILIAL) = RTRIM(SF2.F2_FILIAL) THEN 0 ELSE 1 END
) SA4';
    }

    private function sa4OuterApplyFromSc5Sql(): string
    {
        $sa4 = ProtheusSqlHelper::tbl('SA4010', 'T');

        return 'OUTER APPLY (
    SELECT TOP 1 RTRIM(T.A4_NOME) AS A4_NOME
    FROM ' . $sa4 . '
    WHERE ' . $this->sa4MatchWhereSql('SC5.C5_TRANSP', 'SC5.C5_FILIAL', 'T') . '
    ORDER BY CASE WHEN RTRIM(T.A4_FILIAL) = RTRIM(SC5.C5_FILIAL) THEN 0 ELSE 1 END
) T';
    }

    /**
     * @return array{sql: string, pedmar_select: string}
     */
    private function za4OuterApplyFromSc5Sql(PDO $pdo, string $pedmarCol): array
    {
        $za4 = ProtheusSqlHelper::tbl('ZA4010', 'Z');
        $joinCond = str_replace('ZA4.', 'Z.', $this->za4JoinFromSc5Sql($pdo));
        $za4Select = ['RTRIM(Z.' . $pedmarCol . ') AS za4_pedmar'];
        $za4AprovCol = $this->za4AprovacaoColumn($pdo);
        if ($za4AprovCol !== '') {
            $za4Select[] = 'RTRIM(Z.' . $za4AprovCol . ') AS za4_dtapro';
        }

        return [
            'sql' => 'OUTER APPLY (
    SELECT TOP 1 ' . implode(', ', $za4Select) . '
    FROM ' . $za4 . '
    WHERE ' . $joinCond . '
        AND Z.D_E_L_E_T_ = \' \'
        AND ' . $this->za4NonBlankPredicate($joinCond) . '
) ZA4',
            'pedmar_select' => 'COALESCE(NULLIF(RTRIM(SC5.C5_PEDMAR), \'\'), NULLIF(RTRIM(ZA4.za4_pedmar), \'\'))',
            'aprov_select' => $za4AprovCol !== ''
                ? "NULLIF(RTRIM(ZA4.za4_dtapro), '')"
                : null,
        ];
    }

    /**
     * A ligacao com ZA4 nao pode usar ID Lexos ou pedido marketplace em branco:
     * o TOP 1 cairia sempre no mesmo registro e repetiria o pedido na grade.
     */
    private function za4NonBlankPredicate(string $joinSql): string
    {
        if (str_contains($joinSql, 'C5_ZIDLEX')) {
            return "NULLIF(RTRIM(SC5.C5_ZIDLEX), '') IS NOT NULL";
        }
        if (str_contains($joinSql, 'C5_PEDMAR')) {
            return "NULLIF(RTRIM(SC5.C5_PEDMAR), '') IS NOT NULL";
        }

        return '1 = 0';
    }

    /**
     * Mesma nota com mais de um pedido de venda: fica o que tem C5_PEDMAR.
     * Se os dois tiverem pedido marketplace, os dois permanecem.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function preferRowsWithPedidoMarketplace(array $rows): array
    {
        $byDoc = [];
        foreach ($rows as $index => $row) {
            if (!is_array($row)) {
                continue;
            }
            $doc = trim((string) ($row['F2_DOC'] ?? ''));
            if ($doc === '' || $doc === '0') {
                continue;
            }
            $key = strtoupper(trim((string) ($row['F2_FILIAL'] ?? ''))) . '|' . strtoupper($doc);
            $byDoc[$key][] = $index;
        }

        $drop = [];
        foreach ($byDoc as $indexes) {
            if (count($indexes) < 2) {
                continue;
            }
            $withPedmar = [];
            foreach ($indexes as $index) {
                if (trim((string) ($rows[$index]['C5_PEDMAR'] ?? '')) !== '') {
                    $withPedmar[] = $index;
                }
            }
            if ($withPedmar === [] || count($withPedmar) === count($indexes)) {
                continue;
            }
            foreach ($indexes as $index) {
                if (!in_array($index, $withPedmar, true)) {
                    $drop[$index] = true;
                }
            }
        }

        if ($drop === []) {
            return $rows;
        }

        $kept = [];
        foreach ($rows as $index => $row) {
            if (!isset($drop[$index])) {
                $kept[] = $row;
            }
        }

        return $kept;
    }

    /**
     * Uma linha por NF (filial + doc + serie); prioriza registro com romaneio/saida preenchidos.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function dedupeEnrichedRowsByNf(array $rows): array
    {
        $byNf = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $key = strtoupper(trim((string) ($row['F2_FILIAL'] ?? '')))
                . '|' . strtoupper(trim((string) ($row['F2_DOC'] ?? '')))
                . '|' . strtoupper(trim((string) ($row['F2_SERIE'] ?? '')));
            if ($key === '||') {
                continue;
            }
            if (!isset($byNf[$key]) || $this->enrichedRowRank($row) > $this->enrichedRowRank($byNf[$key])) {
                $byNf[$key] = $row;
            }
        }

        return array_values($byNf);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function enrichedRowRank(array $row): int
    {
        $rank = 0;
        if (trim((string) ($row['ROMANEIO'] ?? '')) !== '') {
            $rank += 4;
        }
        if (trim((string) ($row['DT_SAIDA'] ?? '')) !== '') {
            $rank += 2;
        }
        if (trim((string) ($row['C5_PEDMAR'] ?? '')) !== '') {
            $rank += 8;
        } elseif (trim((string) ($row['PED_Marketplace'] ?? '')) !== '') {
            $rank += 1;
        }

        return $rank;
    }

    /**
     * Filtros opcionais aplicados apos localizar as NFs (volume pequeno).
     *
     * @param array{params: array<string, string>, docs: list<string>, pedidos: list<string>, cpfs: list<string>, saida_filter: bool, batch_ids: bool} $ctx
     */
    private function appendEnrichFilters(array $ctx, PDO $pdo): string
    {
        $params = $ctx['params'];
        $sql = '';

        if ($ctx['cpfs'] !== []) {
            $cgcDigitsSql = "REPLACE(REPLACE(REPLACE(REPLACE(RTRIM(ISNULL(SA1.A1_CGC, '')), '.', ''), '-', ''), '/', ''), ' ', '')";
            $conditions = [];
            foreach (array_keys($ctx['cpfs']) as $i) {
                $conditions[] = $cgcDigitsSql . " LIKE '%' + :cpf_" . $i . " + '%'";
            }
            $sql .= ' AND (' . implode(' OR ', $conditions) . ')';
        }

        if (!empty($ctx['saida_filter'])) {
            $sql .= "
    AND RTRIM(ISNULL(GW1.GW1_DTSAI, '')) <> ''
    AND GW1.GW1_DTSAI BETWEEN :saida_de AND :saida_ate";
        }

        if (isset($params[':marketplace'])) {
            $sql .= ProtheusSqlHelper::marketplaceAndSql($params[':marketplace']);
        }

        $sql .= $this->statusWhereSql($ctx);

        return $sql;
    }

    /**
     * Empurra Romaneio / EDI / SEFAZ para o WHERE (evita carregar o periodo inteiro em PHP).
     *
     * @param array{filtro_romaneio?: string, filtro_edi?: string, filtro_sefaz?: string} $ctx
     */
    private function statusWhereSql(array $ctx): string
    {
        $romaneio = trim((string) ($ctx['filtro_romaneio'] ?? ''));
        $edi = trim((string) ($ctx['filtro_edi'] ?? ''));
        $sefaz = trim((string) ($ctx['filtro_sefaz'] ?? ''));
        if ($romaneio === '' && $edi === '' && $sefaz === '') {
            return '';
        }

        $sql = '';
        $nrrom = "RTRIM(ISNULL(GW1.GW1_NRROM, ''))";
        $sit = "LTRIM(RTRIM(ISNULL(CONVERT(VARCHAR(30), GW1.GW1_SITINT), '')))";
        $fimp = "UPPER(RTRIM(ISNULL(SF2.F2_FIMP, '')))";
        $chaveLen = "LEN(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(RTRIM(ISNULL(SF2.F2_CHVNFE, '')), ' ', ''), '-', ''), '.', ''), '/', ''), CHAR(9), ''))";

        if ($romaneio === 'Sim') {
            $sql .= " AND {$nrrom} <> ''";
        } elseif ($romaneio === 'Não') {
            $sql .= " AND {$nrrom} = ''";
        }

        if ($edi === 'Sim') {
            $sql .= " AND ({$sit} = '1' OR ({$sit} <> '' AND ISNUMERIC({$sit}) = 1 AND ROUND(CONVERT(FLOAT, {$sit}), 0) = 1))";
        } elseif ($edi === 'Não') {
            $sql .= " AND ({$sit} = '' OR {$sit} = '0' OR ({$sit} <> '' AND ISNUMERIC({$sit}) = 1 AND ROUND(CONVERT(FLOAT, {$sit}), 0) = 0))";
        } elseif ($edi === 'Erro') {
            $sql .= " AND ({$sit} = '2' OR ({$sit} <> '' AND ISNUMERIC({$sit}) = 1 AND ROUND(CONVERT(FLOAT, {$sit}), 0) = 2))";
        } elseif ($edi === '—') {
            // Sem NF: caminho SF2 nao tem esses registros.
            $sql .= ' AND 1 = 0';
        }

        if ($sefaz === 'Autorizada') {
            $sql .= " AND {$fimp} NOT IN ('N', 'D') AND {$chaveLen} = 44";
        } elseif ($sefaz === 'Rejeitada') {
            $sql .= " AND {$fimp} IN ('N', 'D')";
        } elseif ($sefaz === 'Pendente') {
            $sql .= " AND {$fimp} NOT IN ('N', 'D') AND {$chaveLen} <> 44";
        } elseif ($sefaz === '—') {
            $sql .= ' AND 1 = 0';
        }

        return $sql;
    }

    /**
     * @param array<string, string> $params
     * @return list<array<string, mixed>>
     */
    private function executeQuery(
        PDO $pdo,
        string $sql,
        array $params,
        ?int $maxRows = null,
        int $queryTimeoutSec = self::QUERY_TIMEOUT_SEC
    ): array {
        $limit = $maxRows ?? self::MAX_RESULT_ROWS;
        $stmt = $pdo->prepare($sql);
        if (defined('PDO::SQLSRV_ATTR_QUERY_TIMEOUT')) {
            $stmt->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, $queryTimeoutSec);
        }
        $stmt->execute($params);

        $rows = [];
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $rows[] = $row;
            if (count($rows) > $limit) {
                throw new \RuntimeException(
                    'Consulta retornou volume excessivo de linhas. Reduza a lista (max. ' . self::MAX_DOC_BATCH . ' notas por consulta).'
                );
            }
        }

        return $rows;
    }

    /**
     * @param array{params: array<string, string>, docs: list<string>, pedidos: list<string>, cpfs: list<string>, saida_filter: bool, batch_ids: bool} $ctx
     */
    private function assertPedidoOrDocBatchRequired(array $ctx): void
    {
        if ($ctx['docs'] !== [] || $ctx['pedidos'] !== [] || $this->hasStatusFilters($ctx)) {
            return;
        }

        throw new \RuntimeException(
            'Informe nota (Doc), pedido marketplace em lote, ou filtre por Romaneio, EDI ou SEFAZ. '
            . 'Consulta apenas por periodo de emissao, marketplace ou CPF nao e permitida neste monitor.'
        );
    }

    private function applyQueryTimeout(PDO $pdo, int $seconds = self::QUERY_TIMEOUT_SEC): void
    {
        if (defined('PDO::SQLSRV_ATTR_QUERY_TIMEOUT')) {
            $pdo->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, $seconds);
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array{docs: list<string>, pedidos: list<string>, cpfs: list<string>}
     */
    private function collectFoundBatchFromResultRows(array $ctx, array $rows): array
    {
        $mapped = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $mapped[] = [
                'batch_doc' => $row['F2_DOC'] ?? '',
                'batch_ped' => $row['PED_Marketplace'] ?? '',
                'batch_cpf' => $row['CPF_CNPJ'] ?? '',
            ];
        }

        return $this->collectFoundBatchFromRows($ctx, $mapped);
    }

    private function exportDirectory(): string
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ml-portal-protheus';
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Nao foi possivel criar pasta temporaria para exportacao.');
        }

        return $dir;
    }

    /**
     * @return array{params: array<string, string>, docs: list<string>, pedidos: list<string>, cpfs: list<string>, saida_filter: bool}
     */
    private function buildFilterContext(
        string $filial,
        string $emissaoDe,
        string $emissaoAte,
        string $marketplace,
        string $docsCsv = '',
        string $pedidosCsv = '',
        string $cpfCnpj = '',
        string $saidaDe = '',
        string $saidaAte = '',
        string $filtroRomaneio = '',
        string $filtroEdi = '',
        string $filtroSefaz = ''
    ): array {
        $params = [
            ':filial' => $this->normalizeFilial($filial),
            ':emissao_de' => $this->normalizeProtheusDate($emissaoDe, '20260101'),
            ':emissao_ate' => $this->normalizeProtheusDate($emissaoAte, date('Ymd')),
        ];
        $marketplace = trim($marketplace);
        if ($marketplace !== '') {
            $params[':marketplace'] = $marketplace;
        }

        $cpfs = $this->parseCpfCnpjBatchFilter($cpfCnpj);
        foreach ($cpfs as $i => $digits) {
            $params[':cpf_' . $i] = $digits;
        }

        $saidaDeNorm = $this->normalizeOptionalProtheusDate($saidaDe);
        $saidaAteNorm = $this->normalizeOptionalProtheusDate($saidaAte);
        if ($saidaDeNorm !== '' && $saidaAteNorm !== '') {
            $params[':saida_de'] = $saidaDeNorm;
            $params[':saida_ate'] = $saidaAteNorm;
        }

        $docs = $this->parseBatchFilter($docsCsv, self::MAX_DOC_BATCH);
        $pedidos = $this->parseBatchFilter($pedidosCsv);
        foreach ($docs as $i => $doc) {
            $params[':doc_' . $i] = $doc;
        }
        foreach ($pedidos as $i => $ped) {
            $params[':ped_' . $i] = $ped;
            $params[':ped_z_' . $i] = $ped;
        }

        return [
            'params' => $params,
            'docs' => $docs,
            'pedidos' => $pedidos,
            'cpfs' => $cpfs,
            'saida_filter' => $saidaDeNorm !== '' && $saidaAteNorm !== '',
            'batch_ids' => $docs !== [] || $pedidos !== [],
            'filtro_romaneio' => $this->normalizeRomaneioFilter($filtroRomaneio),
            'filtro_edi' => $this->normalizeEdiFilter($filtroEdi),
            'filtro_sefaz' => $this->normalizeSefazFilter($filtroSefaz),
        ];
    }

    /** @return array{join_sql: string, pedmar_col: string, notes: list<string>} */
    private function za4JoinMeta(PDO $pdo): array
    {
        if ($this->za4JoinMeta !== null) {
            return $this->za4JoinMeta;
        }

        $settings = $this->connectionService->getConfiguredSettings();
        $cacheKey = md5(
            trim((string) ($settings['host'] ?? ''))
            . '|' . trim((string) ($settings['database_name'] ?? ''))
        );
        $cacheDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ml-portal-protheus';
        $cacheFile = $cacheDir . DIRECTORY_SEPARATOR . 'za4-join-' . $cacheKey . '.json';
        if (is_file($cacheFile)) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached) && isset($cached['join_sql'], $cached['pedmar_col'])) {
                $this->za4JoinMeta = $cached;

                return $this->za4JoinMeta;
            }
        }

        $this->za4JoinMeta = ProtheusZa4LexosSchema::resolveZa4JoinFromSc5($pdo);
        if (!is_dir($cacheDir)) {
            mkdir($cacheDir, 0700, true);
        }
        file_put_contents($cacheFile, json_encode($this->za4JoinMeta, JSON_UNESCAPED_UNICODE));

        return $this->za4JoinMeta;
    }

    private function za4JoinFromSc5Sql(PDO $pdo): string
    {
        return $this->za4JoinMeta($pdo)['join_sql'];
    }

    private function za4PedmarColumn(PDO $pdo): string
    {
        return $this->za4JoinMeta($pdo)['pedmar_col'];
    }

    private function sc5ValorSelectSql(PDO $pdo): string
    {
        if ($this->sc5ValorCol === null) {
            $this->sc5ValorCol = ProtheusZa4LexosSchema::resolveSc5ValorColumn($pdo) ?? '';
        }

        if ($this->sc5ValorCol === '') {
            return '0 AS valbrut';
        }

        return 'SC5.' . $this->sc5ValorCol . ' AS valbrut';
    }

    private function sc5AprovacaoColumn(PDO $pdo): string
    {
        if ($this->sc5AprovacaoCol === null) {
            $this->sc5AprovacaoCol = ProtheusZa4LexosSchema::resolveSc5DataAprovacaoColumn($pdo) ?? '';
        }

        return $this->sc5AprovacaoCol;
    }

    private function za4AprovacaoColumn(PDO $pdo): string
    {
        if ($this->za4AprovacaoCol === null) {
            $this->za4AprovacaoCol = ProtheusZa4LexosSchema::resolveZa4DataAprovacaoColumn($pdo) ?? '';
        }

        return $this->za4AprovacaoCol;
    }

    private function sc5DataAprovacaoSelectSql(
        PDO $pdo,
        string $alias = 'DT_APROVACAO',
        bool $withZa4 = false,
        ?string $za4AprovExpr = null
    ): string {
        $parts = [];
        $sc5Col = $this->sc5AprovacaoColumn($pdo);
        if ($sc5Col !== '') {
            $parts[] = "NULLIF(RTRIM(SC5.{$sc5Col}), '')";
        }
        if ($withZa4) {
            if ($za4AprovExpr !== null && $za4AprovExpr !== '') {
                $parts[] = $za4AprovExpr;
            } else {
                $za4Col = $this->za4AprovacaoColumn($pdo);
                if ($za4Col !== '') {
                    $parts[] = "NULLIF(RTRIM(ZA4.{$za4Col}), '')";
                }
            }
        }
        if ($parts === []) {
            return "'' AS {$alias}";
        }

        return 'COALESCE(' . implode(', ', $parts) . ", '') AS {$alias}";
    }

    private function sf2IdHubColumn(PDO $pdo): string
    {
        if ($this->sf2IdHubCol === null) {
            $this->sf2IdHubCol = ProtheusZa4LexosSchema::resolveSf2IdHubColumn($pdo) ?? '';
        }

        return $this->sf2IdHubCol;
    }

    private function idHubSelectSql(PDO $pdo, bool $withSf2 = true): string
    {
        $parts = [];
        if ($withSf2) {
            $sf2Col = $this->sf2IdHubColumn($pdo);
            if ($sf2Col !== '') {
                $parts[] = "NULLIF(RTRIM(SF2.{$sf2Col}), '')";
            }
        }
        $parts[] = "NULLIF(RTRIM(SC5.C5_ZIDLEX), '')";

        return 'COALESCE(' . implode(', ', $parts) . ", '') AS ID_HUB";
    }

    /**
     * @param array{params: array<string, string>, docs: list<string>, pedidos: list<string>, cpfs: list<string>, saida_filter: bool, batch_ids: bool} $ctx
     * @param list<string> $missingPedidos
     * @return array<string, string>
     */
    private function diagnoseMissingPedidos(PDO $pdo, array $ctx, array $missingPedidos): array
    {
        if ($missingPedidos === []) {
            return [];
        }

        $motivos = array_fill_keys(
            $missingPedidos,
            'Nao localizado em SC5/ZA4 nesta filial (verifique filial e numero informado).'
        );

        try {
            foreach (array_chunk(array_values($missingPedidos), 20) as $chunk) {
                if (!is_array($chunk) || $chunk === []) {
                    continue;
                }
                $this->diagnoseMissingPedidoChunk($pdo, $ctx, $chunk, $motivos);
            }
        } catch (\Throwable) {
            return $motivos;
        }

        return $motivos;
    }

    /**
     * @param list<string> $chunk
     * @param array<string, string> $motivos
     */
    private function diagnoseMissingPedidoChunk(PDO $pdo, array $ctx, array $chunk, array &$motivos): void
    {
        $filial = (string) ($ctx['params'][':filial'] ?? '');
        $emissaoDe = (string) ($ctx['params'][':emissao_de'] ?? '');
        $emissaoAte = (string) ($ctx['params'][':emissao_ate'] ?? '');
        $explained = [];

        $sc5 = ProtheusSqlHelper::tbl('SC5010', 'SC5');
        $sc5Match = ProtheusSqlHelper::pedidoMarketplaceMatchFast('SC5.C5_PEDMAR', $chunk, 'dm');
        $sc5Rows = $this->executeDiagnoseQuery(
            $pdo,
            'SELECT TOP 60
                RTRIM(SC5.C5_PEDMAR) AS c5_pedmar,
                RTRIM(SC5.C5_NOTA) AS c5_nota,
                RTRIM(SC5.C5_SERIE) AS c5_serie
            FROM ' . $sc5 . '
            WHERE SC5.C5_FILIAL = :filial
                AND SC5.D_E_L_E_T_ = \' \'
                AND ' . $sc5Match['sql'],
            array_merge([':filial' => $filial], $sc5Match['params'])
        );

        /** @var array<string, array<string, mixed>> $byPed */
        $byPed = [];
        foreach ($sc5Rows as $row) {
            $stored = trim((string) ($row['c5_pedmar'] ?? ''));
            foreach ($chunk as $ped) {
                if (isset($byPed[$ped]) || !$this->pedidoMatchesRequested($stored, [$ped])) {
                    continue;
                }
                $byPed[$ped] = $row;
            }
        }

        $sf2ByNf = $this->lookupDiagnoseNotas($pdo, $filial, $byPed);
        foreach ($byPed as $ped => $row) {
            $motivos[$ped] = $this->motivoPedidoAusente(
                $ped,
                trim((string) ($row['c5_nota'] ?? '')),
                trim((string) ($row['c5_pedmar'] ?? '')),
                '',
                $sf2ByNf[$this->diagnoseNfKey($row)] ?? null,
                $emissaoDe,
                $emissaoAte
            );
            $explained[$ped] = true;
        }

        $still = [];
        foreach ($chunk as $ped) {
            if (!isset($explained[$ped])) {
                $still[] = $ped;
            }
        }
        if ($still === []) {
            return;
        }

        $za4 = ProtheusSqlHelper::tbl('ZA4010', 'ZA4');
        $pedmarCol = $this->za4PedmarColumn($pdo);
        $za4Match = ProtheusSqlHelper::pedidoMarketplaceMatchFast('ZA4.' . $pedmarCol, $still, 'dmz');
        $za4Rows = $this->executeDiagnoseQuery(
            $pdo,
            'SELECT TOP 60
                RTRIM(ZA4.' . $pedmarCol . ') AS za4_pedmar,
                RTRIM(SC5.C5_PEDMAR) AS c5_pedmar,
                RTRIM(SC5.C5_NOTA) AS c5_nota,
                RTRIM(SC5.C5_SERIE) AS c5_serie
            FROM ' . $za4 . '
            INNER JOIN ' . $sc5 . '
                ON ' . $this->za4JoinFromSc5Sql($pdo) . '
                AND SC5.D_E_L_E_T_ = \' \'
            WHERE ZA4.ZA4_FILIAL = :filial
                AND ZA4.D_E_L_E_T_ = \' \'
                AND ' . $za4Match['sql'],
            array_merge([':filial' => $filial], $za4Match['params'])
        );

        /** @var array<string, array<string, mixed>> $byZa4 */
        $byZa4 = [];
        foreach ($za4Rows as $row) {
            $stored = trim((string) ($row['za4_pedmar'] ?? ''));
            foreach ($still as $ped) {
                if (isset($byZa4[$ped]) || !$this->pedidoMatchesRequested($stored, [$ped])) {
                    continue;
                }
                $byZa4[$ped] = $row;
            }
        }
        if ($byZa4 === []) {
            return;
        }

        $sf2ByNf = $this->lookupDiagnoseNotas($pdo, $filial, $byZa4);
        foreach ($byZa4 as $ped => $row) {
            $motivos[$ped] = $this->motivoPedidoAusente(
                $ped,
                trim((string) ($row['c5_nota'] ?? '')),
                trim((string) ($row['c5_pedmar'] ?? '')),
                trim((string) ($row['za4_pedmar'] ?? '')),
                $sf2ByNf[$this->diagnoseNfKey($row)] ?? null,
                $emissaoDe,
                $emissaoAte
            );
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function diagnoseNfKey(array $row): string
    {
        return strtoupper(trim((string) ($row['c5_nota'] ?? '')))
            . '|' . strtoupper(trim((string) ($row['c5_serie'] ?? '')));
    }

    /**
     * @param array<string, array<string, mixed>> $byPed
     * @return array<string, array{doc: string, emissao: string, transp: string}>
     */
    private function lookupDiagnoseNotas(PDO $pdo, string $filial, array $byPed): array
    {
        $pairs = [];
        foreach ($byPed as $row) {
            $doc = trim((string) ($row['c5_nota'] ?? ''));
            if ($doc === '' || $doc === '0') {
                continue;
            }
            $key = $this->diagnoseNfKey($row);
            $pairs[$key] = [
                'doc' => $doc,
                'serie' => trim((string) ($row['c5_serie'] ?? '')),
            ];
        }
        if ($pairs === []) {
            return [];
        }

        $sf2 = ProtheusSqlHelper::tbl('SF2010', 'SF2');
        $bind = [':filial' => $filial];
        $clauses = [];
        $i = 0;
        foreach ($pairs as $pair) {
            $docKey = ':dx_' . $i;
            $serieKey = ':sx_' . $i;
            $bind[$docKey] = $pair['doc'];
            $bind[$serieKey] = $pair['serie'];
            $clauses[] = '(SF2.F2_DOC = ' . $docKey . ' AND SF2.F2_SERIE = ' . $serieKey . ')';
            $i++;
        }

        $rows = $this->executeDiagnoseQuery(
            $pdo,
            'SELECT TOP 80
                RTRIM(SF2.F2_DOC) AS f2_doc,
                RTRIM(SF2.F2_SERIE) AS f2_serie,
                RTRIM(SF2.F2_EMISSAO) AS f2_emissao,
                RTRIM(SF2.F2_TRANSP) AS f2_transp
            FROM ' . $sf2 . '
            WHERE SF2.F2_FILIAL = :filial
                AND SF2.D_E_L_E_T_ = \' \'
                AND (' . implode(' OR ', $clauses) . ')',
            $bind
        );

        $map = [];
        foreach ($rows as $row) {
            $key = strtoupper(trim((string) ($row['f2_doc'] ?? '')))
                . '|' . strtoupper(trim((string) ($row['f2_serie'] ?? '')));
            $map[$key] = [
                'doc' => trim((string) ($row['f2_doc'] ?? '')),
                'emissao' => trim((string) ($row['f2_emissao'] ?? '')),
                'transp' => trim((string) ($row['f2_transp'] ?? '')),
            ];
        }

        return $map;
    }

    /**
     * @param array{doc: string, emissao: string, transp: string}|null $nf
     */
    private function motivoPedidoAusente(
        string $ped,
        string $c5Nota,
        string $c5Pedmar,
        string $za4Pedmar,
        ?array $nf,
        string $emissaoDe,
        string $emissaoAte
    ): string {
        if ($c5Nota === '' || $c5Nota === '0') {
            return 'Pedido existe em SC5 mas ainda nao faturado (sem nota vinculada).';
        }
        if ($nf === null) {
            return 'Pedido vinculado a nota ' . $c5Nota . ', mas NF nao encontrada em SF2.';
        }

        $f2Doc = $nf['doc'] !== '' ? $nf['doc'] : $c5Nota;
        if (in_array($nf['transp'], self::EXCLUDED_TRANSPORTES, true)) {
            return 'NF ' . $f2Doc . ' com transportadora excluida do monitor (cod. ' . $nf['transp'] . ').';
        }
        if ($emissaoDe !== '' && $emissaoAte !== '' && $nf['emissao'] !== ''
            && ($nf['emissao'] < $emissaoDe || $nf['emissao'] > $emissaoAte)) {
            return 'NF ' . $f2Doc . ' emitida em '
                . $this->formatProtheusDateDisplay($nf['emissao'])
                . ' (fora do periodo de emissao do filtro).';
        }

        $stored = $c5Pedmar !== '' ? $c5Pedmar : $za4Pedmar;
        if ($stored !== '' && strtoupper($stored) !== strtoupper($ped)) {
            return 'Encontrado com numero diferente no Protheus: ' . $stored . '.';
        }

        return 'Existe NF ' . $f2Doc . ' — verifique outros filtros ativos (marketplace, CPF, data saida).';
    }

    /**
     * @param array<string, string> $params
     * @return list<array<string, mixed>>
     */
    private function executeDiagnoseQuery(PDO $pdo, string $sql, array $params): array
    {
        $stmt = $pdo->prepare($sql);
        if (defined('PDO::SQLSRV_ATTR_QUERY_TIMEOUT')) {
            $stmt->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, 12);
        }
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        return is_array($rows) ? $rows : [];
    }

    private function formatProtheusDateDisplay(string $yyyymmdd): string
    {
        if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $yyyymmdd, $m)) {
            return $m[3] . '/' . $m[2] . '/' . $m[1];
        }

        return $yyyymmdd;
    }

    /**
     * @return list<string> apenas digitos (minimo 3), ate 100 itens
     */
    public function parseCpfCnpjBatchFilter(string $input, int $maxItems = 100): array
    {
        $unique = [];
        foreach ($this->parseBatchFilter($input, $maxItems) as $item) {
            $digits = preg_replace('/\D/', '', $item);
            if (strlen($digits) >= 3 && !isset($unique[$digits])) {
                $unique[$digits] = $digits;
            }
        }

        return array_values($unique);
    }

    private function normalizeOptionalProtheusDate(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if (preg_match('/^\d{8}$/', $value)) {
            return $value;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return str_replace('-', '', $value);
        }

        return '';
    }

    /**
     * @return list<string>
     */
    public function parseBatchFilter(string $input, int $maxItems = 100): array
    {
        $input = trim($input);
        if ($input === '') {
            return [];
        }

        $parts = preg_split('/[\s,;]+/', $input) ?: [];
        $items = [];
        foreach ($parts as $part) {
            $value = trim($part);
            if ($value !== '') {
                $items[] = $value;
            }
        }

        $unique = [];
        foreach ($items as $value) {
            $key = strtoupper($value);
            if (!isset($unique[$key])) {
                $unique[$key] = $value;
            }
        }

        return array_slice(array_values($unique), 0, $maxItems);
    }

    /**
     * @param array{params: array<string, string>, docs: list<string>, pedidos: list<string>, cpfs: list<string>, saida_filter: bool} $ctx
     */
    private function baseWhereClause(array $ctx, PDO $pdo, string $joinLead = 'sf2', string $pedidosFilter = 'or'): string
    {
        $params = $ctx['params'];
        $docs = $ctx['docs'];
        $pedidos = $ctx['pedidos'];
        $cpfs = $ctx['cpfs'];
        $batchIds = !empty($ctx['batch_ids']);
        $transports = implode(',', array_map(
            static fn (string $code): string => "'" . str_replace("'", "''", $code) . "'",
            self::EXCLUDED_TRANSPORTES
        ));

        if ($joinLead === 'sc5') {
            $sql = <<<SQL
WHERE SC5.C5_FILIAL = :filial
    AND SC5.D_E_L_E_T_ = ' '
    AND SF2.D_E_L_E_T_ = ' '
SQL;
        } elseif ($joinLead === 'za4') {
            $sql = <<<SQL
WHERE ZA4.ZA4_FILIAL = :filial
    AND ZA4.D_E_L_E_T_ = ' '
    AND SC5.D_E_L_E_T_ = ' '
    AND SF2.D_E_L_E_T_ = ' '
SQL;
        } else {
            $sql = <<<SQL
WHERE SF2.D_E_L_E_T_ = ' '
    AND SF2.F2_FILIAL = :filial
SQL;
        }

        if (!$batchIds) {
            $sql .= "
    AND SF2.F2_TRANSP NOT IN ({$transports})
    AND SF2.F2_EMISSAO BETWEEN :emissao_de AND :emissao_ate";
        }

        if ($cpfs !== []) {
            $cgcDigitsSql = "REPLACE(REPLACE(REPLACE(REPLACE(RTRIM(ISNULL(SA1.A1_CGC, '')), '.', ''), '-', ''), '/', ''), ' ', '')";
            $conditions = [];
            foreach (array_keys($cpfs) as $i) {
                $conditions[] = $cgcDigitsSql . " LIKE '%' + :cpf_" . $i . " + '%'";
            }
            $sql .= ' AND (' . implode(' OR ', $conditions) . ')';
        }

        if (!empty($ctx['saida_filter'])) {
            $sql .= "
    AND RTRIM(ISNULL(GW1.GW1_DTSAI, '')) <> ''
    AND GW1.GW1_DTSAI BETWEEN :saida_de AND :saida_ate";
        }

        if (isset($params[':marketplace'])) {
            $sql .= ProtheusSqlHelper::marketplaceAndSql($params[':marketplace']);
        }

        if ($docs !== []) {
            $placeholders = [];
            foreach (array_keys($docs) as $i) {
                $placeholders[] = ':doc_' . $i;
            }
            $sql .= ' AND RTRIM(SF2.F2_DOC) IN (' . implode(', ', $placeholders) . ')';
        }

        if ($pedidos !== [] && $pedidosFilter !== 'none') {
            $pedmarCol = $this->za4PedmarColumn($pdo);
            if ($pedidosFilter === 'sc5') {
                $sc5Placeholders = [];
                foreach (array_keys($pedidos) as $i) {
                    $sc5Placeholders[] = ':ped_' . $i;
                }
                $sql .= ' AND RTRIM(SC5.C5_PEDMAR) IN (' . implode(', ', $sc5Placeholders) . ')';
            } elseif ($pedidosFilter === 'za4') {
                $za4Placeholders = [];
                foreach (array_keys($pedidos) as $i) {
                    $za4Placeholders[] = ':ped_z_' . $i;
                }
                $sql .= ' AND RTRIM(ZA4.' . $pedmarCol . ') IN (' . implode(', ', $za4Placeholders) . ')';
            } else {
                $sc5Placeholders = [];
                $za4Placeholders = [];
                foreach (array_keys($pedidos) as $i) {
                    $sc5Placeholders[] = ':ped_' . $i;
                    $za4Placeholders[] = ':ped_z_' . $i;
                }
                $sql .= ' AND (RTRIM(SC5.C5_PEDMAR) IN (' . implode(', ', $sc5Placeholders) . ')'
                    . ' OR RTRIM(ZA4.' . $pedmarCol . ') IN (' . implode(', ', $za4Placeholders) . '))';
            }
        }

        $sql .= $this->statusWhereSql($ctx);

        return $sql;
    }

    /**
     * @param array{params: array<string, string>, docs: list<string>, pedidos: list<string>, cpfs: list<string>, saida_filter: bool} $ctx
     */
    private function baseSql(array $ctx, string $joinLead = 'sf2', string $pedidosFilter = 'or', ?PDO $pdo = null): string
    {
        $pdo ??= $this->connectionService->connect();
        $sf2 = ProtheusSqlHelper::tbl('SF2010', 'SF2');
        $gw1 = ProtheusSqlHelper::tbl('GW1010', 'GW1');
        $sc5 = ProtheusSqlHelper::tbl('SC5010', 'SC5');
        $sa1 = ProtheusSqlHelper::tbl('SA1010', 'SA1');
        $sa4 = ProtheusSqlHelper::tbl('SA4010', 'SA4');
        $za4 = ProtheusSqlHelper::tbl('ZA4010', 'ZA4');
        $za4Join = $this->za4JoinFromSc5Sql($pdo);
        $za4NonBlank = $this->za4NonBlankPredicate($za4Join);
        $pedmarCol = $this->za4PedmarColumn($pdo);
        $aprovSql = $this->sc5DataAprovacaoSelectSql($pdo, 'DT_APROVACAO', true);
        $idHubSql = $this->idHubSelectSql($pdo);
        $transpCodSql = $this->transpCodExprSql();

        $select = <<<SQL
SELECT
    SF2.F2_FILIAL,
    SF2.F2_DOC,
    SF2.F2_SERIE,
    RTRIM(ISNULL(SF2.F2_CHVNFE, '')) AS F2_CHVNFE,
    RTRIM(ISNULL(SF2.F2_FIMP, '')) AS F2_FIMP,
    RTRIM(SA1.A1_CGC) AS CPF_CNPJ,
    SUBSTRING(SF2.F2_EMISSAO, 7, 2) + '/' +
        SUBSTRING(SF2.F2_EMISSAO, 5, 2) + '/' +
        SUBSTRING(SF2.F2_EMISSAO, 1, 4) AS F2_EMISSAO,
    SF2.F2_VALBRUT,
    RTRIM(ISNULL(GW1.GW1_NRROM, '')) AS ROMANEIO,
    CASE
        WHEN RTRIM(ISNULL(GW1.GW1_DTSAI, '')) = '' THEN ''
        ELSE SUBSTRING(GW1.GW1_DTSAI, 7, 2) + '/' +
            SUBSTRING(GW1.GW1_DTSAI, 5, 2) + '/' +
            SUBSTRING(GW1.GW1_DTSAI, 1, 4)
    END AS DT_SAIDA,
    RTRIM(ISNULL(GW1.GW1_HRSAI, '')) AS HR_SAIDA,
    RTRIM({$transpCodSql}) AS TRANSP_COD,
    RTRIM(ISNULL(SA4.A4_NOME, '')) AS TRANSP_NOME,
    RTRIM(ISNULL(SC5.C5_PEDMAR, '')) AS C5_PEDMAR,
    COALESCE(NULLIF(RTRIM(SC5.C5_PEDMAR), ''), NULLIF(RTRIM(ZA4.{$pedmarCol}), '')) AS PED_Marketplace,
    {$aprovSql},
    RTRIM(ISNULL(SA1.A1_NOME, '')) AS RAZAO_SOCIAL,
    {$idHubSql},
    SC5.C5_ZMAKET AS Marketplace,
    SC5.C5_NUM AS PED_INTERNO,
    SF2.F2_CLIENTE,
    SF2.F2_LOJA,
    GW1.GW1_SITINT

SQL;

        $supplementalJoins = <<<SQL
LEFT JOIN {$gw1}
    ON GW1.GW1_FILIAL = SF2.F2_FILIAL
    AND GW1.GW1_NRDC = SF2.F2_DOC
    AND GW1.GW1_SERDC = SF2.F2_SERIE
    AND GW1.D_E_L_E_T_ = ' '
LEFT JOIN {$sa1}
    ON RTRIM(SA1.A1_COD) = RTRIM(SF2.F2_CLIENTE)
    AND RTRIM(SA1.A1_LOJA) = RTRIM(SF2.F2_LOJA)
    AND (
        RTRIM(SA1.A1_FILIAL) = RTRIM(SF2.F2_FILIAL)
        OR RTRIM(ISNULL(SA1.A1_FILIAL, '')) = ''
    )
    AND SA1.D_E_L_E_T_ = ' '
LEFT JOIN {$sa4}
    ON (
        RTRIM(SA4.A4_COD) = RTRIM({$transpCodSql})
        OR RIGHT(REPLICATE('0', 6) + RTRIM(SA4.A4_COD), 6) = RIGHT(REPLICATE('0', 6) + RTRIM({$transpCodSql}), 6)
    )
    AND SA4.D_E_L_E_T_ = ' '
    AND (
        RTRIM(SA4.A4_FILIAL) = RTRIM(SF2.F2_FILIAL)
        OR RTRIM(ISNULL(SA4.A4_FILIAL, '')) = ''
    )
SQL;

        if ($joinLead === 'sc5') {
            $from = <<<SQL
FROM {$sc5}
INNER JOIN {$sf2}
    ON SC5.C5_FILIAL = SF2.F2_FILIAL
    AND SC5.C5_NOTA = SF2.F2_DOC
    AND SC5.C5_SERIE = SF2.F2_SERIE
    AND SF2.D_E_L_E_T_ = ' '
LEFT JOIN {$za4}
    ON {$za4Join}
    AND ZA4.D_E_L_E_T_ = ' '
    AND {$za4NonBlank}
{$supplementalJoins}
SQL;
        } elseif ($joinLead === 'za4') {
            $from = <<<SQL
FROM {$za4}
INNER JOIN {$sc5}
    ON {$za4Join}
    AND SC5.D_E_L_E_T_ = ' '
INNER JOIN {$sf2}
    ON SC5.C5_FILIAL = SF2.F2_FILIAL
    AND SC5.C5_NOTA = SF2.F2_DOC
    AND SC5.C5_SERIE = SF2.F2_SERIE
    AND SF2.D_E_L_E_T_ = ' '
{$supplementalJoins}
SQL;
        } else {
            $from = <<<SQL
FROM {$sf2}
INNER JOIN {$sc5}
    ON SC5.C5_FILIAL = SF2.F2_FILIAL
    AND SC5.C5_NOTA = SF2.F2_DOC
    AND SC5.C5_SERIE = SF2.F2_SERIE
    AND SC5.D_E_L_E_T_ = ' '
LEFT JOIN {$za4}
    ON {$za4Join}
    AND ZA4.D_E_L_E_T_ = ' '
    AND {$za4NonBlank}
{$supplementalJoins}
SQL;
        }

        return $select . $from . $this->baseWhereClause($ctx, $pdo, $joinLead, $pedidosFilter);
    }

    private function normalizeFilial(string $filial): string
    {
        $filial = trim($filial);
        if ($filial === '' || !preg_match('/^\d{1,4}$/', $filial)) {
            return '0101';
        }

        return str_pad($filial, 4, '0', STR_PAD_LEFT);
    }

    private function normalizeProtheusDate(string $value, string $fallback): string
    {
        $value = trim($value);
        if (preg_match('/^\d{8}$/', $value)) {
            return $value;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return str_replace('-', '', $value);
        }

        return $fallback;
    }

    public function displayCellText(string $columnKey, mixed $value): string
    {
        if ($columnKey === 'GW1_SITINT') {
            return self::formatSitIntLabel($value);
        }
        if ($columnKey === 'CPF_CNPJ') {
            return self::formatCpfCnpj($value);
        }
        if ($columnKey === 'F2_CHVNFE') {
            return self::formatChaveNfe($value);
        }
        if ($columnKey === 'DT_APROVACAO' || $columnKey === 'DT_PEDIDO') {
            return self::formatDataAprovacao($value);
        }
        if ($columnKey === 'TEM_ROMANEIO' || $columnKey === 'TEM_EDI' || $columnKey === 'SEFAZ_STATUS') {
            return $this->cellText($value);
        }

        $text = $this->cellText($value);

        if ($columnKey === 'ROMANEIO' && $text === '') {
            return 'SEM Nº ROMANEIO';
        }
        if ($columnKey === 'DT_SAIDA' && $text === '') {
            return 'SEM DATA SAIDA';
        }

        return $text;
    }

    public function displayCellHtml(string $columnKey, mixed $value): string
    {
        $raw = $this->cellText($value);

        if ($columnKey === 'STATUS_REGISTRO') {
            $upper = strtoupper($raw);
            if (str_contains($upper, 'EXCLUIDO') || str_contains($upper, 'CANCEL')) {
                return $this->statusBadgeHtml($raw, ['Excluido/Cancelado PV' => 'status-erro'], 'status-erro');
            }

            return $this->statusBadgeHtml($raw !== '' ? $raw : 'Ativo', ['Ativo' => 'status-sim'], 'status-neutro');
        }
        if ($columnKey === 'TEM_ROMANEIO') {
            return $this->statusBadgeHtml($raw, [
                'Sim' => 'status-sim',
                'Não' => 'status-nao',
            ], 'status-neutro');
        }
        if ($columnKey === 'TEM_EDI') {
            return $this->statusBadgeHtml($raw, [
                'Sim' => 'status-sim',
                'Não' => 'status-nao',
                'Erro' => 'status-erro',
            ], 'status-neutro');
        }
        if ($columnKey === 'SEFAZ_STATUS') {
            return $this->statusBadgeHtml($raw, [
                'Autorizada' => 'status-sim',
                'Rejeitada' => 'status-erro',
                'Pendente' => 'status-pendente',
            ], 'status-neutro');
        }
        if ($columnKey === 'STATUS_ENTREGA') {
            $label = $raw !== '' ? $raw : 'Sem ocorrência';

            return '<span class="status-badge status-entrega ' . $this->deliveryStatusClass($label) . '">'
                . htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</span>';
        }

        if ($columnKey === 'DT_PEDIDO') {
            return '<span style="white-space:nowrap;">'
                . htmlspecialchars($this->displayCellText($columnKey, $value), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</span>';
        }
        if ($columnKey === 'ROMANEIO' && $raw === '') {
            return '<span class="cell-empty-alert">SEM Nº ROMANEIO</span>';
        }
        if ($columnKey === 'DT_SAIDA' && $raw === '') {
            return '<span class="cell-empty-alert">SEM DATA SAIDA</span>';
        }

        return htmlspecialchars($this->displayCellText($columnKey, $value), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @param array<string, string> $map
     */
    private function statusBadgeHtml(string $label, array $map, string $fallbackClass): string
    {
        $class = $map[$label] ?? $fallbackClass;

        return '<span class="status-badge ' . $class . '">'
            . htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '</span>';
    }

    private function isEmptyAlertCell(string $columnKey, string $displayText): bool
    {
        return ($columnKey === 'ROMANEIO' && $displayText === 'SEM Nº ROMANEIO')
            || ($columnKey === 'DT_SAIDA' && $displayText === 'SEM DATA SAIDA');
    }

    private function cellText(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        return trim((string) $value);
    }

    /**
     * Rastreio por CPF/CNPJ: todos os pedidos do cliente no Protheus (com ou sem NF).
     *
     * @return array{
     *   rows: list<array<string, mixed>>,
     *   total: int,
     *   page: int,
     *   per_page: int,
     *   total_pages: int,
     *   schema_notes: list<string>,
     *   cpfs_buscados: list<string>,
     *   codigos_buscados: list<string>
     * }
     */
    public function listRastreioPorCpfCnpj(
        string $filial,
        string $emissaoDe,
        string $emissaoAte,
        string $cpfCnpj,
        int $page = 1,
        int $perPage = 50,
        string $marketplace = '',
        bool $somenteAtivos = false,
        string $codCliente = ''
    ): array {
        $page = max(1, $page);
        $perPage = max(10, min(200, $perPage));
        $offset = ($page - 1) * $perPage;

        $pdo = $this->connectionService->connect();
        $this->applyQueryTimeout($pdo);
        $ctx = $this->buildRastreioDocumentoContext(
            $filial,
            $emissaoDe,
            $emissaoAte,
            $cpfCnpj,
            $marketplace,
            $somenteAtivos,
            false,
            $codCliente
        );
        $this->assertCpfCnpjRequired($ctx);

        $total = $this->fetchRastreioDocumentoTotal($pdo, $ctx);
        $rows = $this->fetchRastreioDocumentoPage($pdo, $ctx, $offset, $perPage);
        $rows = $this->finishRastreioDocumentoRows($pdo, $rows);
        $totalPages = $total > 0 ? (int) ceil($total / $perPage) : 1;

        return [
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => $totalPages,
            'schema_notes' => $this->rastreioDocumentoSchemaNotes($pdo),
            'cpfs_buscados' => array_map(
                static fn (string $digits): string => self::formatCpfCnpj($digits),
                $ctx['cpfs']
            ),
            'codigos_buscados' => $ctx['codigos'],
        ];
    }

    public function exportRastreioDocumentoToXlsx(
        string $filial,
        string $emissaoDe,
        string $emissaoAte,
        string $cpfCnpj,
        string $marketplace = '',
        bool $somenteAtivos = false,
        string $codCliente = ''
    ): string {
        if (function_exists('set_time_limit')) {
            set_time_limit(300);
        }

        $pdo = $this->connectionService->connect();
        $this->applyQueryTimeout($pdo);
        $ctx = $this->buildRastreioDocumentoContext(
            $filial,
            $emissaoDe,
            $emissaoAte,
            $cpfCnpj,
            $marketplace,
            $somenteAtivos,
            false,
            $codCliente
        );
        $this->assertCpfCnpjRequired($ctx);

        $rows = $this->finishRastreioDocumentoRows(
            $pdo,
            $this->fetchRastreioDocumentoPage($pdo, $ctx, 0, self::RASTREIO_DOC_MAX_ROWS)
        );
        $total = $this->fetchRastreioDocumentoTotal($pdo, $ctx);
        if ($total > self::RASTREIO_DOC_MAX_ROWS) {
            throw new \RuntimeException(
                'Mais de ' . self::RASTREIO_DOC_MAX_ROWS . ' pedidos no filtro. Reduza o periodo ou refine o CPF/CNPJ ou o codigo do cliente.'
            );
        }

        $columns = self::rastreioDocumentoColumns();
        $headerRow = [];
        foreach (array_values($columns) as $label) {
            $headerRow[] = $this->exportHeaderCell((string) $label);
        }
        $sheet = [$headerRow];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $line = [];
            foreach (array_keys($columns) as $key) {
                $text = $this->displayCellText((string) $key, $row[$key] ?? null);
                $line[] = $this->exportDataCell($row, (string) $key, $text);
            }
            $sheet[] = $line;
        }

        $dir = $this->exportDirectory();
        $safeFilial = preg_replace('/[^0-9]/', '', $this->normalizeFilial($filial)) ?: 'filial';
        $fileName = sprintf('rastreio_cpf_%s_%s.xlsx', $safeFilial, date('Ymd_His'));
        $fullPath = $dir . DIRECTORY_SEPARATOR . $fileName;

        require_once __DIR__ . '/../Lib/SimpleXLSXGen.php';
        $xlsx = SimpleXLSXGen::fromArray($sheet, 'Rastreio CPF');
        if (!$xlsx->saveAs($fullPath)) {
            throw new \RuntimeException('Nao foi possivel gravar o arquivo de exportacao.');
        }

        return $fullPath;
    }

    /**
     * @return array{de: string, ate: string, mes: string}
     */
    public function resolveRastreioMesInterval(string $mesYyyyMm, string $dataCorteMin): array
    {
        $mesYyyyMm = trim($mesYyyyMm);
        if (!preg_match('/^\d{4}-\d{2}$/', $mesYyyyMm)) {
            throw new \RuntimeException('Informe o mes no formato AAAA-MM.');
        }

        $first = $mesYyyyMm . '-01';
        $last = date('Y-m-t', strtotime($first));
        $de = $first < $dataCorteMin ? $dataCorteMin : $first;
        $ate = $last;
        $today = date('Y-m-d');
        if ($ate > $today) {
            $ate = $today;
        }
        if ($de > $ate) {
            throw new \RuntimeException('O mes informado esta inteiramente antes da data de corte.');
        }

        return [
            'de' => $de,
            'ate' => $ate,
            'mes' => $mesYyyyMm,
        ];
    }

    public function listRastreioPorDiaAgrupadoCpf(
        string $filial,
        string $dia,
        string $marketplace = '',
        bool $somenteAtivos = false
    ): array {
        $dia = trim($dia);
        if ($dia === '') {
            throw new \RuntimeException('Informe a data do dia para consultar.');
        }

        $result = $this->listRastreioPeriodoAgrupadoCpf($filial, $dia, $dia, $marketplace, $somenteAtivos);
        $result['dia'] = $dia;

        return $result;
    }

    public function listRastreioPorMesAgrupadoCpf(
        string $filial,
        string $mesYyyyMm,
        string $dataCorteMin,
        string $marketplace = '',
        bool $somenteAtivos = false,
        bool $somenteCpfDuplicados = true
    ): array {
        $interval = $this->resolveRastreioMesInterval($mesYyyyMm, $dataCorteMin);
        $result = $this->listRastreioPeriodoAgrupadoCpf(
            $filial,
            $interval['de'],
            $interval['ate'],
            $marketplace,
            $somenteAtivos,
            $somenteCpfDuplicados,
            self::RASTREIO_MES_QUERY_TIMEOUT_SEC
        );
        $result['mes'] = $interval['mes'];
        $result['emissao_de'] = $interval['de'];
        $result['emissao_ate'] = $interval['ate'];
        $result['somente_cpf_duplicados'] = $somenteCpfDuplicados;

        $pdo = $this->connectionService->connect();
        $this->applyQueryTimeout($pdo, self::RASTREIO_MES_QUERY_TIMEOUT_SEC);
        $result['groups'] = $this->enrichRastreioGroupsWithSkuCompare($pdo, $filial, $result['groups']);
        $skuCol = $this->sc6SkuColumn($pdo);
        $result['schema_notes'][] = $skuCol === ''
            ? 'Comparacao de SKU: SC6/coluna nao encontrada.'
            : 'SKU por pedido via SC6.' . $skuCol . '; pedidos do mesmo CPF comparados pelo conjunto de SKUs.';

        return $result;
    }

    public function exportRastreioDiaToXlsx(
        string $filial,
        string $dia,
        string $marketplace = '',
        bool $somenteAtivos = false
    ): string {
        $dia = trim($dia);
        if ($dia === '') {
            throw new \RuntimeException('Informe a data do dia para exportar.');
        }

        return $this->exportRastreioPeriodoAgrupadoToXlsx(
            $filial,
            $dia,
            $dia,
            $marketplace,
            $somenteAtivos,
            'rastreio_dia',
            'Rastreio dia'
        );
    }

    public function exportRastreioMesToXlsx(
        string $filial,
        string $mesYyyyMm,
        string $dataCorteMin,
        string $marketplace = '',
        bool $somenteAtivos = false,
        bool $somenteCpfDuplicados = true
    ): string {
        $interval = $this->resolveRastreioMesInterval($mesYyyyMm, $dataCorteMin);

        return $this->exportRastreioPeriodoAgrupadoToXlsx(
            $filial,
            $interval['de'],
            $interval['ate'],
            $marketplace,
            $somenteAtivos,
            'rastreio_mes_' . str_replace('-', '', $interval['mes']),
            'Rastreio mes',
            $somenteCpfDuplicados
        );
    }

    /**
     * @return array{
     *   groups: list<array{
     *     cpf_digits: string,
     *     cpf_cnpj: string,
     *     razao_social: string,
     *     pedido_count: int,
     *     rows: list<array<string, mixed>>
     *   }>,
     *   total: int,
     *   total_grupos: int,
     *   emissao_de: string,
     *   emissao_ate: string,
     *   truncated: bool,
     *   schema_notes: list<string>
     * }
     */
    private function listRastreioPeriodoAgrupadoCpf(
        string $filial,
        string $emissaoDe,
        string $emissaoAte,
        string $marketplace = '',
        bool $somenteAtivos = false,
        bool $somenteCpfDuplicados = false,
        int $queryTimeoutSec = self::QUERY_TIMEOUT_SEC
    ): array {
        $pdo = $this->connectionService->connect();
        $this->applyQueryTimeout($pdo, $queryTimeoutSec);
        $ctx = $this->buildRastreioDocumentoContext(
            $filial,
            $emissaoDe,
            $emissaoAte,
            '',
            $marketplace,
            $somenteAtivos,
            $somenteCpfDuplicados
        );

        $total = $this->fetchRastreioDocumentoTotal($pdo, $ctx);
        $truncated = $total > self::RASTREIO_DOC_MAX_ROWS;
        $limit = min($total > 0 ? $total : 0, self::RASTREIO_DOC_MAX_ROWS);
        $rows = $limit > 0
            ? $this->fetchRastreioDocumentoPage($pdo, $ctx, 0, $limit)
            : [];
        $rows = $somenteCpfDuplicados
            ? $this->finishRastreioDocumentoRowsLeve($pdo, $rows)
            : $this->finishRastreioDocumentoRows($pdo, $rows);
        $groups = $this->groupRastreioRowsByCpf($rows);
        if ($somenteCpfDuplicados) {
            $groups = $this->filterRastreioGroupsComMaisDeUmPedido($groups);
            $total = 0;
            foreach ($groups as $group) {
                $total += (int) ($group['pedido_count'] ?? 0);
            }
        }

        return [
            'groups' => $groups,
            'total' => $total,
            'total_grupos' => count($groups),
            'emissao_de' => $emissaoDe,
            'emissao_ate' => $emissaoAte,
            'truncated' => $truncated,
            'schema_notes' => $this->rastreioDocumentoSchemaNotes($pdo),
        ];
    }

    /**
     * @param list<array<string, mixed>> $groups
     * @return list<array<string, mixed>>
     */
    private function filterRastreioGroupsComMaisDeUmPedido(array $groups): array
    {
        $filtered = [];
        foreach ($groups as $group) {
            $count = (int) ($group['pedido_count'] ?? 0);
            if ($count > 1) {
                $filtered[] = $group;
            }
        }

        return $filtered;
    }

    private function exportRastreioPeriodoAgrupadoToXlsx(
        string $filial,
        string $emissaoDe,
        string $emissaoAte,
        string $marketplace,
        bool $somenteAtivos,
        string $filePrefix,
        string $sheetTitle,
        bool $somenteCpfDuplicados = false
    ): string {
        if (function_exists('set_time_limit')) {
            set_time_limit(300);
        }

        $timeout = $somenteCpfDuplicados ? self::RASTREIO_MES_QUERY_TIMEOUT_SEC : self::QUERY_TIMEOUT_SEC;
        $pdo = $this->connectionService->connect();
        $this->applyQueryTimeout($pdo, $timeout);
        $ctx = $this->buildRastreioDocumentoContext(
            $filial,
            $emissaoDe,
            $emissaoAte,
            '',
            $marketplace,
            $somenteAtivos,
            $somenteCpfDuplicados
        );

        $total = $this->fetchRastreioDocumentoTotal($pdo, $ctx);
        if ($total > self::RASTREIO_DOC_MAX_ROWS) {
            throw new \RuntimeException(
                'Mais de ' . self::RASTREIO_DOC_MAX_ROWS . ' pedidos no periodo. Refine o marketplace ou reduza o recorte.'
            );
        }

        $rows = $this->fetchRastreioDocumentoPage($pdo, $ctx, 0, self::RASTREIO_DOC_MAX_ROWS);
        $rows = $somenteCpfDuplicados
            ? $this->finishRastreioDocumentoRowsLeve($pdo, $rows)
            : $this->finishRastreioDocumentoRows($pdo, $rows);
        $groups = $this->groupRastreioRowsByCpf($rows);
        if ($somenteCpfDuplicados) {
            $groups = $this->filterRastreioGroupsComMaisDeUmPedido($groups);
        }

        $columns = self::rastreioDocumentoColumns();
        $headerRow = [];
        foreach (array_values($columns) as $label) {
            $headerRow[] = $this->exportHeaderCell((string) $label);
        }
        $sheet = [$headerRow];
        foreach ($groups as $group) {
            foreach ($group['rows'] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $line = [];
                foreach (array_keys($columns) as $key) {
                    $text = $this->displayCellText((string) $key, $row[$key] ?? null);
                    $line[] = $this->exportDataCell($row, (string) $key, $text);
                }
                $sheet[] = $line;
            }
        }

        $dir = $this->exportDirectory();
        $safeFilial = preg_replace('/[^0-9]/', '', $this->normalizeFilial($filial)) ?: 'filial';
        $fileName = sprintf('%s_%s_%s.xlsx', $filePrefix, $safeFilial, date('Ymd_His'));
        $fullPath = $dir . DIRECTORY_SEPARATOR . $fileName;

        require_once __DIR__ . '/../Lib/SimpleXLSXGen.php';
        $xlsx = SimpleXLSXGen::fromArray($sheet, $sheetTitle);
        if (!$xlsx->saveAs($fullPath)) {
            throw new \RuntimeException('Nao foi possivel gravar o arquivo de exportacao.');
        }

        return $fullPath;
    }

    /**
     * @param list<array<string, mixed>> $groups
     * @return list<array<string, mixed>>
     */
    private function enrichRastreioGroupsWithSkuCompare(PDO $pdo, string $filial, array $groups): array
    {
        if ($groups === []) {
            return $groups;
        }

        $skuCol = $this->sc6SkuColumn($pdo);
        $needsLookup = false;
        foreach ($groups as $group) {
            foreach ($group['rows'] ?? [] as $row) {
                if (is_array($row) && !array_key_exists('SKU_ASSINATURA', $row)) {
                    $needsLookup = true;
                    break 2;
                }
            }
        }
        if ($needsLookup && $skuCol === '') {
            foreach ($groups as $i => $group) {
                $groups[$i]['sku_compare_label'] = 'SC6 indisponivel';
                $groups[$i]['sku_compare_code'] = 'unavailable';
            }

            return $groups;
        }

        $skuMap = [];
        if ($needsLookup) {
            $pedidos = [];
            foreach ($groups as $group) {
                foreach ($group['rows'] ?? [] as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $ped = $this->pedidoInternoKey($row['PED_INTERNO'] ?? '');
                    if ($ped !== '') {
                        $pedidos[$ped] = $ped;
                    }
                }
            }
            $skuMap = $this->lookupSkusByPedidosInternos($pdo, $filial, array_values($pedidos), $skuCol, $this->sc6QtyColumn($pdo));
        }

        foreach ($groups as $gi => $group) {
            $signatures = [];
            $pedidoSkuLabels = [];

            foreach ($group['rows'] ?? [] as $ri => $row) {
                if (!is_array($row)) {
                    continue;
                }
                $ped = $this->pedidoInternoKey($row['PED_INTERNO'] ?? '');
                if (array_key_exists('SKU_ASSINATURA', $row)) {
                    $pack = [
                        'label' => trim((string) ($row['SKUS_PEDIDO'] ?? '')),
                        'signature' => trim((string) ($row['SKU_ASSINATURA'] ?? '')),
                    ];
                } else {
                    $pack = $ped !== '' && isset($skuMap[$ped]) ? $skuMap[$ped] : ['label' => '', 'signature' => ''];
                }
                $row['SKUS_PEDIDO'] = $pack['label'];
                $row['SKU_ASSINATURA'] = $pack['signature'];
                $groups[$gi]['rows'][$ri] = $row;

                if ($ped !== '') {
                    $signatures[] = $pack['signature'];
                    $pedidoSkuLabels[] = [
                        'pedido' => $ped,
                        'ped_mkp' => trim((string) ($row['PED_Marketplace'] ?? '')),
                        'skus' => $pack['label'],
                    ];
                }
            }

            $pedidoCount = (int) ($group['pedido_count'] ?? count($group['rows'] ?? []));
            if ($pedidoCount <= 1) {
                $groups[$gi]['sku_compare_code'] = 'single';
                $groups[$gi]['sku_compare_label'] = '';
                continue;
            }

            $nonEmpty = array_values(array_filter($signatures, static fn (string $s): bool => $s !== ''));
            if ($nonEmpty === []) {
                $groups[$gi]['sku_compare_code'] = 'empty';
                $groups[$gi]['sku_compare_label'] = 'Itens/SKU nao localizados no SC6';
            } elseif (count(array_unique($nonEmpty)) === 1) {
                $groups[$gi]['sku_compare_code'] = 'same';
                $groups[$gi]['sku_compare_label'] = 'Mesmos SKUs em todos os pedidos';
                $groups[$gi]['sku_compare_skus'] = $nonEmpty[0] !== '' ? ($pedidoSkuLabels[0]['skus'] ?? '') : '';
            } else {
                $groups[$gi]['sku_compare_code'] = 'different';
                $groups[$gi]['sku_compare_label'] = 'SKUs diferentes entre os pedidos';
                $groups[$gi]['sku_compare_pedidos'] = $pedidoSkuLabels;
            }
        }

        return $groups;
    }

    private function pedidoInternoKey(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_int($value) || is_float($value)) {
            $ped = trim((string) (int) $value);
        } else {
            $ped = trim((string) $value);
        }
        if ($ped === '') {
            return '';
        }

        return $ped;
    }

    /**
     * Variantes de numero de pedido para bater C6_NUM no Protheus (com/sem zeros).
     *
     * @return list<string>
     */
    private function pedidoSqlLookupKeys(mixed $ped): array
    {
        $ped = $this->pedidoInternoKey($ped);
        if ($ped === '') {
            return [];
        }

        $variants = [$ped];
        $digits = preg_replace('/\D+/', '', $ped) ?? '';
        if ($digits !== '') {
            $core = ltrim($digits, '0') ?: '0';
            foreach ([6, 9, 11, 13] as $len) {
                $variants[] = str_pad($core, $len, '0', STR_PAD_LEFT);
            }
        }

        return array_values(array_unique($variants));
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function attachSkusToRastreioRows(PDO $pdo, array $rows): array
    {
        $skuCol = $this->sc6SkuColumn($pdo);
        $filial = '';
        $pedidos = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            if ($filial === '') {
                $filial = trim((string) ($row['F2_FILIAL'] ?? ''));
            }
            $ped = $this->pedidoInternoKey($row['PED_INTERNO'] ?? '');
            if ($ped !== '') {
                $pedidos[$ped] = $ped;
            }
        }

        $skuMap = [];
        if ($skuCol !== '' && $pedidos !== []) {
            $skuMap = $this->lookupSkusByPedidosInternos(
                $pdo,
                $filial,
                array_values($pedidos),
                $skuCol,
                $this->sc6QtyColumn($pdo),
                true
            );
        }

        foreach ($rows as $i => $row) {
            if (!is_array($row)) {
                continue;
            }
            $ped = $this->pedidoInternoKey($row['PED_INTERNO'] ?? '');
            $pack = $ped !== '' && isset($skuMap[$ped]) ? $skuMap[$ped] : ['label' => '', 'signature' => ''];
            $rows[$i]['SKUS_PEDIDO'] = $pack['label'];
            $rows[$i]['SKU_ASSINATURA'] = $pack['signature'];
        }

        return $rows;
    }

    private function sc6SkuColumn(PDO $pdo): string
    {
        if ($this->sc6SkuCol === null) {
            $this->sc6SkuCol = ProtheusZa4LexosSchema::resolveSc6SkuColumn($pdo) ?? '';
        }

        return $this->sc6SkuCol;
    }

    private function sc6QtyColumn(PDO $pdo): string
    {
        if ($this->sc6QtyCol === null) {
            $col = ProtheusZa4LexosSchema::resolveSc6QtyColumn($pdo);
            $this->sc6QtyCol = $col ?? '';
        }

        return $this->sc6QtyCol;
    }

    /**
     * @param list<string> $pedidosInternos
     * @return array<string, array{label: string, signature: string}>
     */
    private function lookupSkusByPedidosInternos(
        PDO $pdo,
        string $filial,
        array $pedidosInternos,
        string $skuCol,
        string $qtyCol,
        bool $includeDeleted = false
    ): array {
        $sqlPedidos = [];
        foreach ($pedidosInternos as $rawPed) {
            foreach ($this->pedidoSqlLookupKeys($rawPed) as $variant) {
                $sqlPedidos[$variant] = $variant;
            }
        }
        $sqlPedidos = array_values($sqlPedidos);
        if ($sqlPedidos === []) {
            return [];
        }

        $filial = $this->normalizeFilial($filial);
        $sc6 = ProtheusSqlHelper::tbl('SC6010', 'C6');
        $qtyExpr = $qtyCol !== ''
            ? 'CAST(C6.' . $qtyCol . ' AS VARCHAR(32))'
            : "'1'";

        /** @var array<string, list<array{sku: string, qty: string}>> $linesByPedido */
        $linesByPedido = [];
        /** @var array<string, list<array{sku: string, qty: string}>> $deletedByPedido */
        $deletedByPedido = [];

        foreach (array_chunk($sqlPedidos, 80) as $chunk) {
            $placeholders = [];
            $params = [':filial' => $filial];
            foreach ($chunk as $i => $ped) {
                $key = ':ped_' . $i;
                $placeholders[] = $key;
                $params[$key] = $ped;
            }

            $deletedSql = $includeDeleted ? '' : "
    AND C6.D_E_L_E_T_ = ' '";
            $deletedSelect = $includeDeleted ? ",
    RTRIM(C6.D_E_L_E_T_) AS ITEM_DEL" : '';
            $sql = 'SELECT
    RTRIM(C6.C6_NUM) AS C6_NUM,
    RTRIM(C6.' . $skuCol . ') AS SKU,
    RTRIM(' . $qtyExpr . ') AS QTD' . $deletedSelect . '
FROM ' . $sc6 . '
WHERE C6.C6_FILIAL = :filial' . $deletedSql . '
    AND RTRIM(C6.C6_NUM) IN (' . implode(', ', $placeholders) . ')
ORDER BY C6.C6_NUM, C6.C6_ITEM';

            try {
                $rows = $this->executeQuery($pdo, $sql, ProtheusSqlHelper::paramsForSql($sql, $params), 15000);
            } catch (\Throwable) {
                continue;
            }

            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $ped = $this->pedidoInternoKey($row['C6_NUM'] ?? '');
                $sku = trim((string) ($row['SKU'] ?? ''));
                if ($ped === '' || $sku === '') {
                    continue;
                }
                $qty = trim((string) ($row['QTD'] ?? '1'));
                if ($qty === '' || $qty === '0') {
                    $qty = '1';
                }
                $line = ['sku' => $sku, 'qty' => $qty];
                $deleted = trim((string) ($row['ITEM_DEL'] ?? '')) !== '';
                if ($deleted) {
                    $deletedByPedido[$ped][] = $line;
                } else {
                    $linesByPedido[$ped][] = $line;
                }
            }
        }

        if ($includeDeleted) {
            foreach ($deletedByPedido as $ped => $lines) {
                if (!isset($linesByPedido[$ped])) {
                    $linesByPedido[$ped] = $lines;
                }
            }
        }

        $map = [];
        foreach ($linesByPedido as $ped => $lines) {
            $pack = $this->buildPedidoSkuPack($lines);
            foreach ($this->pedidoSqlLookupKeys($ped) as $variant) {
                $map[$variant] = $pack;
            }
        }

        return $map;
    }

    /**
     * @param list<array{sku: string, qty: string}> $lines
     * @return array{label: string, signature: string}
     */
    private function buildPedidoSkuPack(array $lines): array
    {
        if ($lines === []) {
            return ['label' => '', 'signature' => ''];
        }

        usort($lines, static fn (array $a, array $b): int => strcmp($a['sku'], $b['sku']));

        $parts = [];
        foreach ($lines as $line) {
            $parts[] = $line['sku'] . ' x' . $this->formatSkuQty((string) $line['qty']);
        }

        $uniqueSkus = array_values(array_unique(array_map(static fn (array $line): string => $line['sku'], $lines)));
        sort($uniqueSkus);

        return [
            'label' => implode(', ', $parts),
            'signature' => implode('|', $uniqueSkus),
        ];
    }

    private function formatSkuQty(string $qty): string
    {
        $qty = str_replace(',', '.', trim($qty));
        if ($qty === '' || !is_numeric($qty)) {
            return '1';
        }

        $number = (float) $qty;
        if ($number <= 0) {
            return '1';
        }
        if (abs($number - round($number)) < 0.0001) {
            return (string) (int) round($number);
        }

        return rtrim(rtrim(number_format($number, 2, '.', ''), '0'), '.');
    }

    private function groupRastreioRowsByCpf(array $rows): array
    {
        /** @var array<string, array{cpf_digits: string, cpf_cnpj: string, razao_social: string, pedido_count: int, rows: list<array<string, mixed>>}> $byDigits */
        $byDigits = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rawCgc = trim((string) ($row['CPF_CNPJ'] ?? ''));
            $digits = preg_replace('/\D+/', '', $rawCgc) ?? '';
            $key = $digits !== '' ? $digits : ('_cli_' . md5(trim((string) ($row['RAZAO_SOCIAL'] ?? '')) . '|' . (string) ($row['PED_INTERNO'] ?? '')));

            if (!isset($byDigits[$key])) {
                $byDigits[$key] = [
                    'cpf_digits' => $digits,
                    'cpf_cnpj' => $digits !== '' ? self::formatCpfCnpj($digits) : ($rawCgc !== '' ? $rawCgc : '(sem CPF/CNPJ)'),
                    'razao_social' => trim((string) ($row['RAZAO_SOCIAL'] ?? '')),
                    'pedido_count' => 0,
                    'rows' => [],
                ];
            }

            $nome = trim((string) ($row['RAZAO_SOCIAL'] ?? ''));
            if ($nome !== '' && ($byDigits[$key]['razao_social'] === '' || strlen($nome) > strlen($byDigits[$key]['razao_social']))) {
                $byDigits[$key]['razao_social'] = $nome;
            }

            $byDigits[$key]['rows'][] = $row;
            $byDigits[$key]['pedido_count']++;
        }

        $groups = array_values($byDigits);
        usort($groups, static function (array $a, array $b): int {
            $nameCmp = strcasecmp($a['razao_social'], $b['razao_social']);
            if ($nameCmp !== 0) {
                return $nameCmp;
            }

            return strcmp($a['cpf_cnpj'], $b['cpf_cnpj']);
        });

        return $groups;
    }

    /**
     * @return array{
     *   params: array<string, string>,
     *   cpfs: list<string>,
     *   filtro_marketplace: string,
     *   somente_ativos: bool,
     *   codigos: list<string>
     * }
     */
    private function buildRastreioDocumentoContext(
        string $filial,
        string $emissaoDe,
        string $emissaoAte,
        string $cpfCnpj,
        string $marketplace = '',
        bool $somenteAtivos = false,
        bool $somenteCpfDuplicados = false,
        string $codCliente = ''
    ): array {
        $params = [
            ':filial' => $this->normalizeFilial($filial),
            ':emissao_de' => $this->normalizeProtheusDate($emissaoDe, '20260101'),
            ':emissao_ate' => $this->normalizeProtheusDate($emissaoAte, date('Ymd')),
        ];
        $marketplace = trim($marketplace);
        if ($marketplace !== '') {
            $params[':marketplace'] = $marketplace;
        }

        $cpfs = $this->parseCpfCnpjBatchFilter($cpfCnpj);
        foreach ($cpfs as $i => $digits) {
            $params[':cpf_' . $i] = $digits;
        }
        $codigos = $this->parseCodClienteBatchFilter($codCliente);
        foreach ($codigos as $i => $codigo) {
            $params[':cli_' . $i] = $codigo;
        }
        if ($somenteCpfDuplicados) {
            $params[':dup_filial'] = $params[':filial'];
            $params[':dup_emissao_de'] = $params[':emissao_de'];
            $params[':dup_emissao_ate'] = $params[':emissao_ate'];
            if ($marketplace !== '') {
                $params[':dup_marketplace'] = $marketplace;
            }
        }

        return [
            'params' => $params,
            'cpfs' => $cpfs,
            'codigos' => $codigos,
            'filtro_marketplace' => $marketplace,
            'somente_ativos' => $somenteAtivos,
            'somente_cpf_duplicados' => $somenteCpfDuplicados,
            'consulta_leve' => $somenteCpfDuplicados,
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function finishRastreioDocumentoRows(PDO $pdo, array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }

        $rows = $this->enrichRowsWithStatuses($rows);
        $rows = $this->attachSkusToRastreioRows($pdo, $rows);

        return array_map(fn (array $row): array => $this->normalizeRastreioDocumentoRow($row), $rows);
    }

    /**
     * Versao rapida (sem EDI/entrega) para recortes grandes — ex.: duplicados no mes.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function finishRastreioDocumentoRowsLeve(PDO $pdo, array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }

        $rows = array_map(fn (array $row): array => $this->enrichRowWithStatuses($row), $rows);
        foreach ($rows as $i => $row) {
            $rows[$i]['STATUS_ENTREGA'] = '';
        }
        $rows = $this->attachSkusToRastreioRows($pdo, $rows);

        return array_map(fn (array $row): array => $this->normalizeRastreioDocumentoRow($row), $rows);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function normalizeRastreioDocumentoRow(array $row): array
    {
        $statusParts = [];
        foreach ($row as $key => $value) {
            $key = (string) $key;
            if (!str_starts_with($key, 'C5_')) {
                continue;
            }
            $text = trim((string) $value);
            if ($text === '') {
                continue;
            }
            $statusParts[] = $key . '=' . $text;
        }
        $row['STATUS_SC5'] = implode(' | ', $statusParts);
        $row['STATUS_ZA4'] = trim((string) ($row['STATUS_ZA4'] ?? ''));
        $row['ERRO_ZA4'] = trim((string) ($row['ERRO_ZA4'] ?? ''));
        $row['STATUS_NF_TRANSMISSAO'] = ProtheusNfeMonitorService::formatF2FimpLabel($row['F2_FIMP'] ?? '');
        $row['STATUS_REGISTRO'] = trim((string) ($row['STATUS_REGISTRO'] ?? 'Ativo'));
        if ($row['STATUS_REGISTRO'] === '') {
            $row['STATUS_REGISTRO'] = 'Ativo';
        }

        return $row;
    }

    public function rastreioRowAlertClass(array $row): string
    {
        $registro = strtoupper(trim((string) ($row['STATUS_REGISTRO'] ?? '')));
        if (str_contains($registro, 'EXCLUIDO') || str_contains($registro, 'CANCEL')) {
            return 'row-alert-cancelado';
        }
        $nfTx = strtoupper(trim((string) ($row['STATUS_NF_TRANSMISSAO'] ?? '')));
        if (str_contains($nfTx, 'NEGADO') || str_contains($nfTx, 'DENEGADO')) {
            return 'row-alert-cancelado';
        }
        if (strtoupper(trim((string) ($row['SEFAZ_STATUS'] ?? ''))) === 'REJEITADA') {
            return 'row-alert-cancelado';
        }

        return '';
    }

    /** @param array{cpfs: list<string>, codigos?: list<string>} $ctx */
    private function assertCpfCnpjRequired(array $ctx): void
    {
        if (($ctx['cpfs'] ?? []) === [] && ($ctx['codigos'] ?? []) === []) {
            throw new \RuntimeException(
                'Informe um CPF/CNPJ ou o codigo do cliente no Protheus (A1_COD). '
                . 'Separe varios valores por virgula ou ponto-e-virgula.'
            );
        }
    }

    /**
     * Codigos de cliente (A1_COD). Numericos com menos de 6 digitos tambem
     * entram com zeros a esquerda, no tamanho padrao do Protheus.
     *
     * @return list<string>
     */
    private function parseCodClienteBatchFilter(string $input, int $maxItems = 50): array
    {
        $unique = [];
        foreach ($this->parseBatchFilter($input, $maxItems) as $item) {
            $code = strtoupper((string) preg_replace('/\s+/', '', $item));
            $code = (string) preg_replace('/[\/\-].*$/', '', $code);
            if ($code === '' || strlen($code) > 15 || !preg_match('/^[A-Z0-9]+$/', $code)) {
                continue;
            }
            $unique[$code] = $code;
            if (ctype_digit($code) && strlen($code) < 6) {
                $padded = str_pad($code, 6, '0', STR_PAD_LEFT);
                $unique[$padded] = $padded;
            }
        }

        return array_values($unique);
    }

    /** @return list<string> */
    private function rastreioDocumentoSchemaNotes(PDO $pdo): array
    {
        $notes = [];
        if ($this->sc5UsuarioColumn($pdo) === '' && $this->za4UsuarioColumn($pdo) === '') {
            $notes[] = 'Coluna de usuario nao detectada no SC5/ZA4 — verifique customizacoes no Protheus.';
        }
        if ($this->sc5EmissaoColumn($pdo) === '') {
            $notes[] = 'Data do pedido (SC5): usando data da NF quando existir.';
        }
        $statusCols = $this->sc5PedidoStatusColumns($pdo);
        if ($statusCols !== []) {
            $notes[] = 'Status SC5 detectados: ' . implode(', ', $statusCols) . '.';
        }
        $za4St = $this->za4StatusColumn($pdo);
        if ($za4St !== '') {
            $notes[] = 'Status ZA4 via coluna ' . $za4St . '.';
        }

        return $notes;
    }

    /** @return list<string> */
    private function sc5PedidoStatusColumns(PDO $pdo): array
    {
        if ($this->sc5StatusCols === null) {
            $this->sc5StatusCols = ProtheusZa4LexosSchema::resolveSc5PedidoStatusColumns($pdo);
        }

        return $this->sc5StatusCols;
    }

    private function za4StatusColumn(PDO $pdo): string
    {
        if ($this->za4StatusCol === null) {
            $this->za4StatusCol = ProtheusZa4LexosSchema::resolveZa4StatusColumn($pdo) ?? '';
        }

        return $this->za4StatusCol;
    }

    private function za4ErroColumn(PDO $pdo): string
    {
        if ($this->za4ErroCol === null) {
            $this->za4ErroCol = ProtheusZa4LexosSchema::resolveZa4ErroColumn($pdo) ?? '';
        }

        return $this->za4ErroCol;
    }

    private function sc5StatusFieldsSelectSql(PDO $pdo): string
    {
        $lines = [
            "CASE WHEN RTRIM(ISNULL(SC5.D_E_L_E_T_, ' ')) IN ('', ' ') THEN 'Ativo' ELSE 'Excluido/Cancelado PV' END AS STATUS_REGISTRO",
        ];
        foreach ($this->sc5PedidoStatusColumns($pdo) as $col) {
            $lines[] = "RTRIM(ISNULL(SC5.{$col}, '')) AS {$col}";
        }

        return implode(",\n    ", $lines);
    }

    private function gw1OuterApplyFromSc5Sql(): string
    {
        $gw1 = ProtheusSqlHelper::tbl('GW1010', 'G');

        return 'OUTER APPLY (
    SELECT TOP 1
        G.GW1_NRROM,
        G.GW1_DTSAI,
        G.GW1_HRSAI,
        G.GW1_SITINT
    FROM ' . $gw1 . '
    WHERE G.GW1_FILIAL = SC5.C5_FILIAL
        AND G.GW1_NRDC = SC5.C5_NOTA
        AND G.GW1_SERDC = SC5.C5_SERIE
        AND G.D_E_L_E_T_ = \' \'
        AND RTRIM(ISNULL(SC5.C5_NOTA, \'\')) NOT IN (\'\', \'0\')
    ORDER BY G.GW1_DTSAI DESC, G.GW1_NRROM DESC
) GW1';
    }

    private function sc5EmissaoColumn(PDO $pdo): string
    {
        if ($this->sc5EmissaoCol === null) {
            $this->sc5EmissaoCol = ProtheusZa4LexosSchema::resolveSc5EmissaoColumn($pdo) ?? '';
        }

        return $this->sc5EmissaoCol;
    }

    private function sc5OrigemColumn(PDO $pdo): string
    {
        if ($this->sc5OrigemCol === null) {
            $this->sc5OrigemCol = ProtheusZa4LexosSchema::resolveSc5OrigemColumn($pdo) ?? '';
        }

        return $this->sc5OrigemCol;
    }

    private function sc5UsuarioColumn(PDO $pdo): string
    {
        if ($this->sc5UsuarioCol === null) {
            $this->sc5UsuarioCol = ProtheusZa4LexosSchema::resolveSc5UsuarioColumn($pdo) ?? '';
        }

        return $this->sc5UsuarioCol;
    }

    private function za4UsuarioColumn(PDO $pdo): string
    {
        if ($this->za4UsuarioCol === null) {
            $this->za4UsuarioCol = ProtheusZa4LexosSchema::resolveZa4UsuarioColumn($pdo) ?? '';
        }

        return $this->za4UsuarioCol;
    }

    private function za4MarketColumn(PDO $pdo): string
    {
        if ($this->za4MarketCol === null) {
            $this->za4MarketCol = ProtheusZa4LexosSchema::resolveZa4MarketColumn($pdo) ?? '';
        }

        return $this->za4MarketCol;
    }

    private function protheusDateExpr(string $columnExpr): string
    {
        return "CASE WHEN {$columnExpr} = '' THEN '' ELSE "
            . "SUBSTRING({$columnExpr}, 7, 2) + '/' + SUBSTRING({$columnExpr}, 5, 2) + '/' + SUBSTRING({$columnExpr}, 1, 4) END";
    }

    /** Data do pedido (dd/mm/aaaa) com a hora da integracao ZA4, quando existir. */
    private function protheusDateWithOptionalTimeExpr(string $dateExpr, ?string $timeExpr): string
    {
        if ($timeExpr === null || $timeExpr === '') {
            return $dateExpr;
        }

        $time = 'COALESCE(' . $timeExpr . ", '')";

        return "CASE WHEN ({$dateExpr}) = '' THEN '' "
            . "WHEN {$time} = '' THEN ({$dateExpr}) "
            . "ELSE ({$dateExpr}) + ' ' + {$time} END";
    }

    /**
     * @param array{params: array<string, string>, cpfs: list<string>, filtro_marketplace: string} $ctx
     * @return array{select: string, from: string, where: string, order: string, bind: array<string, string>}
     */
    private function rastreioDocumentoQueryParts(PDO $pdo, array $ctx): array
    {
        if (!empty($ctx['consulta_leve'])) {
            return $this->rastreioDocumentoQueryPartsLeve($pdo, $ctx);
        }

        $sc5 = ProtheusSqlHelper::tbl('SC5010', 'SC5');
        $sf2 = ProtheusSqlHelper::tbl('SF2010', 'SF2');
        $sa1 = ProtheusSqlHelper::tbl('SA1010', 'SA1');
        $pedmarCol = $this->za4PedmarColumn($pdo);
        $za4Apply = $this->za4RastreioOuterApplyFromSc5Sql($pdo, $pedmarCol);
        $sc5EmissaoCol = $this->sc5EmissaoColumn($pdo);
        $sc5EmissaoRaw = $sc5EmissaoCol !== ''
            ? "RTRIM(ISNULL(SC5.{$sc5EmissaoCol}, ''))"
            : "''";
        $nfEmissaoRaw = "RTRIM(ISNULL(SF2.F2_EMISSAO, ''))";
        $pedidoDateRaw = "COALESCE(NULLIF({$nfEmissaoRaw}, ''), NULLIF({$sc5EmissaoRaw}, ''))";

        $origemParts = [
            "NULLIF(RTRIM(SC5.C5_ZMAKET), '')",
        ];
        $za4MktCol = $this->za4MarketColumn($pdo);
        if ($za4MktCol !== '') {
            $origemParts[] = "NULLIF(RTRIM(ZA4.za4_market), '')";
        }
        $sc5Origem = $this->sc5OrigemColumn($pdo);
        if ($sc5Origem !== '') {
            $origemParts[] = "NULLIF(RTRIM(SC5.{$sc5Origem}), '')";
        }

        $usuarioParts = [];
        $sc5Usu = $this->sc5UsuarioColumn($pdo);
        if ($sc5Usu !== '') {
            $usuarioParts[] = "NULLIF(RTRIM(SC5.{$sc5Usu}), '')";
        }
        if ($za4Apply['usuario_select'] !== null) {
            $usuarioParts[] = $za4Apply['usuario_select'];
        }

        $dtPedidoExpr = $sc5EmissaoCol !== ''
            ? $this->protheusDateExpr($sc5EmissaoRaw)
            : $this->protheusDateExpr($nfEmissaoRaw);
        $dtPedidoExpr = $this->protheusDateWithOptionalTimeExpr($dtPedidoExpr, $za4Apply['hora_expr'] ?? null);

        $select = 'SELECT
    RTRIM(SC5.C5_FILIAL) AS F2_FILIAL,
    RTRIM(ISNULL(SF2.F2_DOC, \'\')) AS F2_DOC,
    RTRIM(ISNULL(SF2.F2_SERIE, \'\')) AS F2_SERIE,
    RTRIM(ISNULL(SF2.F2_FIMP, \'\')) AS F2_FIMP,
    RTRIM(ISNULL(SF2.F2_CHVNFE, \'\')) AS F2_CHVNFE,
    RTRIM(ISNULL(GW1.GW1_NRROM, \'\')) AS ROMANEIO,
    RTRIM(ISNULL(GW1.GW1_SITINT, \'\')) AS GW1_SITINT,
    ' . $dtPedidoExpr . ' AS DT_PEDIDO,
    ' . $this->protheusDateExpr($nfEmissaoRaw) . ' AS F2_EMISSAO,
    ' . $this->sc5DataAprovacaoSelectSql(
            $pdo,
            'DT_APROVACAO',
            true,
            $za4Apply['aprov_select'] ?? null
        ) . ',
    ' . $this->sc5StatusFieldsSelectSql($pdo) . ',
    ' . ($za4Apply['status_select'] ?? "'' AS STATUS_ZA4") . ',
    ' . ($za4Apply['erro_select'] ?? "'' AS ERRO_ZA4") . ',
    COALESCE(' . implode(', ', $origemParts) . ", '') AS ORIGEM,
    RTRIM(ISNULL(SC5.C5_ZMAKET, '')) AS Marketplace,
    RTRIM(ISNULL(SC5.C5_TRANSP, '')) AS TRANSP_COD,
    RTRIM(ISNULL(T.A4_NOME, '')) AS TRANSP_NOME,
    COALESCE(" . ($usuarioParts !== [] ? implode(', ', $usuarioParts) : "''") . ", '') AS USUARIO_INTERACAO,
    " . $za4Apply['pedmar_select'] . ' AS PED_Marketplace,
    SC5.C5_NUM AS PED_INTERNO,
    RTRIM(ISNULL(SA1.A1_COD, \'\')) AS COD_CLIENTE,
    RTRIM(ISNULL(SA1.A1_CGC, \'\')) AS CPF_CNPJ,
    RTRIM(COALESCE(
        NULLIF(RTRIM(ISNULL(SA1.A1_NOME, \'\')), \'\'),
        NULLIF(RTRIM(ISNULL(SA1.A1_NREDUZ, \'\')), \'\'),
        \'\'
    )) AS RAZAO_SOCIAL,
    ' . $this->idHubSelectSql($pdo, true);

        $from = "FROM {$sc5}
INNER JOIN {$sa1}
    ON RTRIM(SA1.A1_COD) = RTRIM(SC5.C5_CLIENTE)
    AND RTRIM(SA1.A1_LOJA) = RTRIM(SC5.C5_LOJACLI)
    AND SA1.D_E_L_E_T_ = ' '
    AND (
        RTRIM(SA1.A1_FILIAL) = RTRIM(SC5.C5_FILIAL)
        OR RTRIM(ISNULL(SA1.A1_FILIAL, '')) = ''
    )
LEFT JOIN {$sf2}
    ON SC5.C5_FILIAL = SF2.F2_FILIAL
    AND SC5.C5_NOTA = SF2.F2_DOC
    AND SC5.C5_SERIE = SF2.F2_SERIE
    AND RTRIM(ISNULL(SC5.C5_NOTA, '')) NOT IN ('', '0')
{$za4Apply['sql']}
{$this->sa4OuterApplyFromSc5Sql()}
{$this->gw1OuterApplyFromSc5Sql()}";

        $where = 'WHERE SC5.C5_FILIAL = :filial
    AND ' . $pedidoDateRaw . " BETWEEN :emissao_de AND :emissao_ate"
            . $this->rastreioCpfWhereSql($ctx)
            . $this->rastreioCodClienteWhereSql($ctx);
        if (!empty($ctx['somente_ativos'])) {
            $where .= "
    AND RTRIM(ISNULL(SC5.D_E_L_E_T_, ' ')) IN ('', ' ')";
        }

        if (isset($ctx['params'][':marketplace'])) {
            $where .= ProtheusSqlHelper::marketplaceAndSql($ctx['params'][':marketplace']);
        }
        if (!empty($ctx['somente_cpf_duplicados'])) {
            $where .= $this->rastreioSomenteCpfDuplicadosWhereSql($pdo, $ctx);
        }

        $order = 'ORDER BY ' . $pedidoDateRaw . ' DESC, SC5.C5_NUM DESC';

        return [
            'select' => $select,
            'from' => $from,
            'where' => $where,
            'order' => $order,
            'bind' => $ctx['params'],
        ];
    }

    /**
     * Consulta enxuta (SC5+SA1+NF) para listar duplicados por CPF sem ZA4/GW1/EDI.
     *
     * @param array{params: array<string, string>, cpfs: list<string>, filtro_marketplace: string} $ctx
     * @return array{select: string, from: string, where: string, order: string, bind: array<string, string>}
     */
    private function rastreioDocumentoQueryPartsLeve(PDO $pdo, array $ctx): array
    {
        $sc5 = ProtheusSqlHelper::tbl('SC5010', 'SC5');
        $sf2 = ProtheusSqlHelper::tbl('SF2010', 'SF2');
        $sa1 = ProtheusSqlHelper::tbl('SA1010', 'SA1');
        $sc5EmissaoCol = $this->sc5EmissaoColumn($pdo);
        $sc5EmissaoRaw = $sc5EmissaoCol !== ''
            ? "RTRIM(ISNULL(SC5.{$sc5EmissaoCol}, ''))"
            : "''";
        $nfEmissaoRaw = "RTRIM(ISNULL(SF2.F2_EMISSAO, ''))";
        $pedidoDateRaw = "COALESCE(NULLIF({$nfEmissaoRaw}, ''), NULLIF({$sc5EmissaoRaw}, ''))";
        $dtPedidoExpr = $sc5EmissaoCol !== ''
            ? $this->protheusDateExpr($sc5EmissaoRaw)
            : $this->protheusDateExpr($nfEmissaoRaw);

        $select = 'SELECT
    RTRIM(SC5.C5_FILIAL) AS F2_FILIAL,
    RTRIM(ISNULL(SF2.F2_DOC, \'\')) AS F2_DOC,
    RTRIM(ISNULL(SF2.F2_SERIE, \'\')) AS F2_SERIE,
    RTRIM(ISNULL(SF2.F2_FIMP, \'\')) AS F2_FIMP,
    RTRIM(ISNULL(SF2.F2_CHVNFE, \'\')) AS F2_CHVNFE,
    \'\' AS ROMANEIO,
    \'\' AS GW1_SITINT,
    ' . $dtPedidoExpr . ' AS DT_PEDIDO,
    ' . $this->protheusDateExpr($nfEmissaoRaw) . ' AS F2_EMISSAO,
    \'\' AS DT_APROVACAO,
    ' . $this->sc5StatusFieldsSelectSql($pdo) . ',
    \'\' AS STATUS_ZA4,
    \'\' AS ERRO_ZA4,
    RTRIM(ISNULL(SC5.C5_ZMAKET, \'\')) AS ORIGEM,
    RTRIM(ISNULL(SC5.C5_ZMAKET, \'\')) AS Marketplace,
    RTRIM(ISNULL(SC5.C5_TRANSP, \'\')) AS TRANSP_COD,
    \'\' AS TRANSP_NOME,
    \'\' AS USUARIO_INTERACAO,
    RTRIM(ISNULL(SC5.C5_PEDMAR, \'\')) AS PED_Marketplace,
    SC5.C5_NUM AS PED_INTERNO,
    RTRIM(ISNULL(SA1.A1_COD, \'\')) AS COD_CLIENTE,
    RTRIM(ISNULL(SA1.A1_CGC, \'\')) AS CPF_CNPJ,
    RTRIM(COALESCE(
        NULLIF(RTRIM(ISNULL(SA1.A1_NOME, \'\')), \'\'),
        NULLIF(RTRIM(ISNULL(SA1.A1_NREDUZ, \'\')), \'\'),
        \'\'
    )) AS RAZAO_SOCIAL,
    \'\' AS ID_HUB';

        $from = "FROM {$sc5}
INNER JOIN {$sa1}
    ON RTRIM(SA1.A1_COD) = RTRIM(SC5.C5_CLIENTE)
    AND RTRIM(SA1.A1_LOJA) = RTRIM(SC5.C5_LOJACLI)
    AND SA1.D_E_L_E_T_ = ' '
    AND (
        RTRIM(SA1.A1_FILIAL) = RTRIM(SC5.C5_FILIAL)
        OR RTRIM(ISNULL(SA1.A1_FILIAL, '')) = ''
    )
LEFT JOIN {$sf2}
    ON SC5.C5_FILIAL = SF2.F2_FILIAL
    AND SC5.C5_NOTA = SF2.F2_DOC
    AND SC5.C5_SERIE = SF2.F2_SERIE
    AND RTRIM(ISNULL(SC5.C5_NOTA, '')) NOT IN ('', '0')";

        $where = 'WHERE SC5.C5_FILIAL = :filial
    AND ' . $pedidoDateRaw . " BETWEEN :emissao_de AND :emissao_ate"
            . $this->rastreioCpfWhereSql($ctx)
            . $this->rastreioCodClienteWhereSql($ctx);
        if (!empty($ctx['somente_ativos'])) {
            $where .= "
    AND RTRIM(ISNULL(SC5.D_E_L_E_T_, ' ')) IN ('', ' ')";
        }
        if (isset($ctx['params'][':marketplace'])) {
            $where .= ProtheusSqlHelper::marketplaceAndSql($ctx['params'][':marketplace']);
        }
        if (!empty($ctx['somente_cpf_duplicados'])) {
            $where .= $this->rastreioSomenteCpfDuplicadosWhereSql($pdo, $ctx);
        }

        $order = 'ORDER BY ' . $pedidoDateRaw . ' DESC, SC5.C5_NUM DESC';

        return [
            'select' => $select,
            'from' => $from,
            'where' => $where,
            'order' => $order,
            'bind' => $ctx['params'],
        ];
    }

    /**
     * @param array{params: array<string, string>, cpfs: list<string>} $ctx
     */
    private function rastreioCpfDigitsExpr(string $sa1Alias = 'SA1'): string
    {
        return "REPLACE(REPLACE(REPLACE(REPLACE(RTRIM(ISNULL({$sa1Alias}.A1_CGC, '')), '.', ''), '-', ''), '/', ''), ' ', '')";
    }

    /**
     * @param array{params: array<string, string>, somente_ativos?: bool} $ctx
     */
    private function rastreioSomenteCpfDuplicadosWhereSql(PDO $pdo, array $ctx): string
    {
        $cgcMain = $this->rastreioCpfDigitsExpr('SA1');
        $sc5 = ProtheusSqlHelper::tbl('SC5010', 'SC5X');
        $sa1 = ProtheusSqlHelper::tbl('SA1010', 'SA1X');
        $sf2 = ProtheusSqlHelper::tbl('SF2010', 'SF2X');
        $sc5EmissaoCol = $this->sc5EmissaoColumn($pdo);
        $sc5EmissaoRaw = $sc5EmissaoCol !== ''
            ? "RTRIM(ISNULL(SC5X.{$sc5EmissaoCol}, ''))"
            : "''";
        $nfEmissaoRaw = "RTRIM(ISNULL(SF2X.F2_EMISSAO, ''))";
        $pedidoDateRaw = "COALESCE(NULLIF({$nfEmissaoRaw}, ''), NULLIF({$sc5EmissaoRaw}, ''))";
        $cgcSub = $this->rastreioCpfDigitsExpr('SA1X');

        $ativoSql = '';
        if (!empty($ctx['somente_ativos'])) {
            $ativoSql = "
                AND RTRIM(ISNULL(SC5X.D_E_L_E_T_, ' ')) IN ('', ' ')";
        }

        $marketSql = '';
        if (isset($ctx['params'][':dup_marketplace'])) {
            $marketSql = str_replace('SC5.', 'SC5X.', ProtheusSqlHelper::marketplaceAndSql($ctx['params'][':dup_marketplace']));
            $marketSql = str_replace(':marketplace', ':dup_marketplace', $marketSql);
        }

        return "
    AND NULLIF({$cgcMain}, '') IS NOT NULL
    AND {$cgcMain} IN (
        SELECT dup.CPF_DIGITS
        FROM (
            SELECT
                {$cgcSub} AS CPF_DIGITS
            FROM {$sc5}
            INNER JOIN {$sa1}
                ON RTRIM(SA1X.A1_COD) = RTRIM(SC5X.C5_CLIENTE)
                AND RTRIM(SA1X.A1_LOJA) = RTRIM(SC5X.C5_LOJACLI)
                AND SA1X.D_E_L_E_T_ = ' '
                AND (
                    RTRIM(SA1X.A1_FILIAL) = RTRIM(SC5X.C5_FILIAL)
                    OR RTRIM(ISNULL(SA1X.A1_FILIAL, '')) = ''
                )
            LEFT JOIN {$sf2}
                ON SC5X.C5_FILIAL = SF2X.F2_FILIAL
                AND SC5X.C5_NOTA = SF2X.F2_DOC
                AND SC5X.C5_SERIE = SF2X.F2_SERIE
                AND RTRIM(ISNULL(SC5X.C5_NOTA, '')) NOT IN ('', '0')
            WHERE SC5X.C5_FILIAL = :dup_filial
                AND {$pedidoDateRaw} BETWEEN :dup_emissao_de AND :dup_emissao_ate"
            . $ativoSql
            . $marketSql . "
                AND NULLIF({$cgcSub}, '') IS NOT NULL
            GROUP BY {$cgcSub}
            HAVING COUNT(DISTINCT RTRIM(SC5X.C5_NUM)) > 1
        ) dup
    )";
    }

    private function rastreioCpfWhereSql(array $ctx): string
    {
        if (($ctx['cpfs'] ?? []) === []) {
            return '';
        }

        $cgcDigitsSql = $this->rastreioCpfDigitsExpr('SA1');
        $conditions = [];
        foreach (array_keys($ctx['cpfs']) as $i) {
            $conditions[] = $cgcDigitsSql . " LIKE '%' + :cpf_" . $i . " + '%'";
        }

        return ' AND (' . implode(' OR ', $conditions) . ')';
    }

    /** @param array{codigos?: list<string>} $ctx */
    private function rastreioCodClienteWhereSql(array $ctx): string
    {
        $codigos = $ctx['codigos'] ?? [];
        if ($codigos === []) {
            return '';
        }

        $placeholders = [];
        foreach (array_keys($codigos) as $i) {
            $placeholders[] = ':cli_' . $i;
        }

        return ' AND RTRIM(SA1.A1_COD) IN (' . implode(', ', $placeholders) . ')';
    }

    /**
     * @return array{sql: string, pedmar_select: string, aprov_select: ?string, usuario_select: ?string}
     */
    private function za4RastreioOuterApplyFromSc5Sql(PDO $pdo, string $pedmarCol): array
    {
        $base = $this->za4OuterApplyFromSc5Sql($pdo, $pedmarCol);
        $za4 = ProtheusSqlHelper::tbl('ZA4010', 'Z');
        $joinCond = str_replace('ZA4.', 'Z.', $this->za4JoinFromSc5Sql($pdo));

        $za4Select = ['RTRIM(Z.' . $pedmarCol . ') AS za4_pedmar'];
        $za4AprovCol = $this->za4AprovacaoColumn($pdo);
        if ($za4AprovCol !== '') {
            $za4Select[] = 'RTRIM(Z.' . $za4AprovCol . ') AS za4_dtapro';
        }
        $za4UsuCol = $this->za4UsuarioColumn($pdo);
        if ($za4UsuCol !== '') {
            $za4Select[] = 'RTRIM(Z.' . $za4UsuCol . ') AS za4_usuario';
        }
        $za4MktCol = $this->za4MarketColumn($pdo);
        if ($za4MktCol !== '') {
            $za4Select[] = 'RTRIM(Z.' . $za4MktCol . ') AS za4_market';
        }
        $za4StatusCol = $this->za4StatusColumn($pdo);
        if ($za4StatusCol !== '') {
            $za4Select[] = 'RTRIM(Z.' . $za4StatusCol . ') AS za4_status';
        }
        $za4ErroCol = $this->za4ErroColumn($pdo);
        if ($za4ErroCol !== '') {
            $za4Select[] = 'RTRIM(Z.' . $za4ErroCol . ') AS za4_erro';
        }
        $za4HoraCol = $this->za4HoraColumn($pdo);
        if ($za4HoraCol !== '') {
            $za4Select[] = 'RTRIM(Z.' . $za4HoraCol . ') AS za4_hora';
        }
        $za4DtCriCol = $this->za4DtCriColumn($pdo);
        if ($za4DtCriCol !== '') {
            $za4Select[] = 'RTRIM(Z.' . $za4DtCriCol . ') AS za4_dtcri';
        }
        $horaParts = [];
        if ($za4HoraCol !== '') {
            $horaParts[] = "NULLIF(RTRIM(ZA4.za4_hora), '')";
        }
        if ($za4DtCriCol !== '') {
            $horaParts[] = "NULLIF(SUBSTRING(REPLACE(RTRIM(ZA4.za4_dtcri), 'T', ' '), 12, 5), '')";
        }

        return [
            'sql' => 'OUTER APPLY (
    SELECT TOP 1 ' . implode(', ', $za4Select) . '
    FROM ' . $za4 . '
    WHERE ' . $joinCond . '
        AND Z.D_E_L_E_T_ = \' \'
        AND ' . $this->za4NonBlankPredicate($joinCond) . '
) ZA4',
            'pedmar_select' => $base['pedmar_select'],
            'aprov_select' => $base['aprov_select'] ?? null,
            'usuario_select' => $za4UsuCol !== ''
                ? "NULLIF(RTRIM(ZA4.za4_usuario), '')"
                : null,
            'status_select' => $za4StatusCol !== ''
                ? "NULLIF(RTRIM(ZA4.za4_status), '') AS STATUS_ZA4"
                : "'' AS STATUS_ZA4",
            'erro_select' => $za4ErroCol !== ''
                ? "NULLIF(RTRIM(ZA4.za4_erro), '') AS ERRO_ZA4"
                : "'' AS ERRO_ZA4",
            'hora_expr' => $horaParts === [] ? null : implode(', ', $horaParts),
        ];
    }

    private function za4HoraColumn(PDO $pdo): string
    {
        if ($this->za4HoraCol === null) {
            $this->za4HoraCol = ProtheusZa4LexosSchema::resolveZa4HoraColumn($pdo) ?? '';
        }

        return $this->za4HoraCol;
    }

    private function za4DtCriColumn(PDO $pdo): string
    {
        if ($this->za4DtCriCol === null) {
            $this->za4DtCriCol = ProtheusZa4LexosSchema::resolveZa4DataCriacaoColumn($pdo) ?? '';
        }

        return $this->za4DtCriCol;
    }

    /**
     * @param array{params: array<string, string>, cpfs: list<string>, filtro_marketplace: string} $ctx
     */
    private function fetchRastreioDocumentoTotal(PDO $pdo, array $ctx): int
    {
        $parts = $this->rastreioDocumentoQueryParts($pdo, $ctx);
        $sql = 'SELECT COUNT(1) AS total ' . $parts['from'] . ' ' . $parts['where'];
        $stmt = $pdo->prepare($sql);
        if (defined('PDO::SQLSRV_ATTR_QUERY_TIMEOUT')) {
            $stmt->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, $this->rastreioQueryTimeoutSec($ctx));
        }
        $stmt->execute(ProtheusSqlHelper::paramsForSql($sql, $parts['bind']));
        $row = $stmt->fetch();

        return (int) ($row['total'] ?? 0);
    }

    private function rastreioQueryTimeoutSec(array $ctx): int
    {
        return !empty($ctx['somente_cpf_duplicados'])
            ? self::RASTREIO_MES_QUERY_TIMEOUT_SEC
            : self::QUERY_TIMEOUT_SEC;
    }

    /**
     * @param array{params: array<string, string>, cpfs: list<string>, filtro_marketplace: string} $ctx
     * @return list<array<string, mixed>>
     */
    private function fetchRastreioDocumentoPage(PDO $pdo, array $ctx, int $offset, int $limit): array
    {
        $parts = $this->rastreioDocumentoQueryParts($pdo, $ctx);
        $sql = $parts['select'] . ' ' . $parts['from'] . ' ' . $parts['where'] . ' '
            . $parts['order'] . ' OFFSET ' . max(0, $offset) . ' ROWS FETCH NEXT ' . max(1, $limit) . ' ROWS ONLY';

        return $this->executeQuery(
            $pdo,
            $sql,
            ProtheusSqlHelper::paramsForSql($sql, $parts['bind']),
            self::RASTREIO_DOC_MAX_ROWS,
            $this->rastreioQueryTimeoutSec($ctx)
        );
    }
}
