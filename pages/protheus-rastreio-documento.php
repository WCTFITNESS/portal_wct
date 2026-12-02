<?php

declare(strict_types=1);

use App\Repositories\ProtheusSettingsRepository;
use App\Services\ProtheusPedidosMonitorService;

$feedback = null;
$feedbackClass = 'ok';
$result = null;

$req = array_merge($_GET, $_POST);
$filial = trim((string) ($req['filial'] ?? '0101'));
$settings = $app['protheusSettingsRepository']->getSettings();
$dataCorte = ProtheusSettingsRepository::resolveDataCorte($settings);
$emissaoDe = trim((string) ($req['emissao_de'] ?? $dataCorte));
$emissaoAte = trim((string) ($req['emissao_ate'] ?? date('Y-m-d')));
$cpfCnpj = trim((string) ($req['cpf_cnpj'] ?? ''));
$codCliente = trim((string) ($req['cod_cliente'] ?? ''));
$marketplace = trim((string) ($req['marketplace'] ?? ''));
$page = max(1, (int) ($req['p'] ?? 1));
$perPage = max(10, min(200, (int) ($req['per_page'] ?? 50)));
$somenteAtivos = ($_POST['somente_ativos'] ?? $_GET['somente_ativos'] ?? '0') === '1';
$shouldQuery = isset($req['filtrar']);

if ($emissaoDe === '') {
    $emissaoDe = $dataCorte;
}
if ($emissaoDe < $dataCorte) {
    $emissaoDe = $dataCorte;
}

$monitorService = $app['protheusPedidosMonitorService'];
$columns = ProtheusPedidosMonitorService::rastreioDocumentoColumns();
$marketplaceOptions = [];

if ($settings === null) {
    $feedback = 'Configure o Protheus em Config Protheus antes de consultar.';
    $feedbackClass = 'err';
    $shouldQuery = false;
} elseif (!$app['protheusConnectionService']->isDriverAvailable()) {
    $feedback = 'Driver SQL Server (pdo_sqlsrv ou pdo_dblib) nao disponivel neste PHP.';
    $feedbackClass = 'err';
    $shouldQuery = false;
} else {
    try {
        $marketplaceOptions = $monitorService->defaultMarketplaceOptions();
        if ($marketplace !== '' && !in_array($marketplace, $marketplaceOptions, true)) {
            $marketplace = '';
        }
    } catch (Throwable $exception) {
        $feedback = 'Erro ao preparar filtros: ' . $exception->getMessage();
        $feedbackClass = 'err';
        $shouldQuery = false;
    }
}

function protheus_rastreio_doc_query(array $overrides = []): string
{
    global $baseUrl, $filial, $emissaoDe, $emissaoAte, $cpfCnpj, $codCliente, $marketplace, $perPage, $somenteAtivos;

    $params = array_merge([
        'page' => 'protheus-rastreio-documento',
        'filial' => $filial,
        'emissao_de' => $emissaoDe,
        'emissao_ate' => $emissaoAte,
        'cpf_cnpj' => $cpfCnpj,
        'cod_cliente' => $codCliente,
        'marketplace' => $marketplace,
        'per_page' => (string) $perPage,
        'somente_ativos' => $somenteAtivos ? '1' : '0',
        'filtrar' => '1',
    ], $overrides);

    foreach ($params as $key => $value) {
        if ($value === null || $value === '') {
            unset($params[$key]);
        }
    }
    if (isset($overrides['export'])) {
        unset($params['filtrar']);
    }

    return portal_wct_public_path($baseUrl, 'index.php?' . http_build_query($params));
}

?>
<section class="card protheus-monitor-card">
    <style>
        .protheus-filters .filter-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 12px 16px;
            margin-bottom: 12px;
        }
        .protheus-filters label { display: flex; flex-direction: column; gap: 4px; font-size: .82rem; font-weight: 600; color: #334155; }
        .protheus-filters input, .protheus-filters select {
            font-weight: 500;
            padding: 8px 10px;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
        }
        .protheus-filters label.filter-span-2 { grid-column: span 2; }
        .filter-actions { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; margin-top: 8px; }
        .table-wrap { overflow-x: auto; margin-top: 16px; }
        .protheus-table { width: 100%; border-collapse: collapse; font-size: .82rem; }
        .protheus-table th, .protheus-table td { border-bottom: 1px solid #e2e8f0; padding: 8px 10px; text-align: left; vertical-align: top; }
        .protheus-table th { background: #f1f5f9; position: sticky; top: 0; }
        .col-row-num { width: 42px; color: #64748b; }
        tr.row-alert-cancelado { background: #fef2f2 !important; }
        .protheus-legend .legend-item { display: inline-block; padding: 4px 10px; border-radius: 6px; font-size: .82rem; }
        .protheus-legend .legend-cancelado { background: #fecaca; color: #991b1b; }
        .pagination { display: flex; align-items: center; gap: 14px; margin-top: 12px; flex-wrap: wrap; font-size: .88rem; }
        @media (max-width: 900px) {
            .protheus-filters .filter-grid { grid-template-columns: 1fr 1fr; }
            .protheus-filters label.filter-span-2 { grid-column: span 2; }
        }
    </style>

    <h1>Rastreio por CPF / CNPJ ou codigo do cliente</h1>
    <p style="font-size:.88rem;margin-bottom:8px;">
        <a href="<?= htmlspecialchars(portal_wct_public_path($baseUrl, 'index.php?page=protheus-rastreio-dia')) ?>">Rastreio por dia</a>
        ·
        <a href="<?= htmlspecialchars(portal_wct_public_path($baseUrl, 'index.php?page=protheus-rastreio-mes')) ?>">Rastreio por mês (agrupado por CPF)</a>
    </p>
    <p>
        Lista <strong>todos os pedidos</strong> do cliente no Protheus no periodo informado — inclusive
        <strong>excluídos/cancelados no PV</strong> — com transportadora, status do SC5, integracao (ZA4), NF, romaneio, EDI e entrega.
        Informe o <strong>CPF/CNPJ</strong> ou, se tiver só o cadastro, o <strong>codigo do cliente</strong> (A1_COD no Protheus).
    </p>
    <div class="protheus-legend" style="margin:12px 0;">
        <span class="legend-item legend-cancelado">Pedido excluído / NF negada</span>
    </div>
    <p style="font-size:.9rem;color:#64748b;">
        Data de corte (config): <strong><?= htmlspecialchars(date('d/m/Y', strtotime($dataCorte))) ?></strong>
        — pedidos ou NFs anteriores nao entram no recorte.
    </p>

    <?php if ($feedback !== null && !$shouldQuery): ?>
        <p class="msg <?= htmlspecialchars($feedbackClass) ?>"><?= htmlspecialchars($feedback) ?></p>
    <?php endif; ?>

    <form method="post" class="protheus-filters">
        <input type="hidden" name="page" value="protheus-rastreio-documento">
        <div class="filter-grid">
            <label class="filter-span-2">CPF / CNPJ
                <input type="text" name="cpf_cnpj" value="<?= htmlspecialchars($cpfCnpj) ?>"
                    placeholder="000.000.000-00 ou 00.000.000/0000-00" autocomplete="off">
            </label>
            <label class="filter-span-2">Codigo do cliente (Protheus)
                <input type="text" name="cod_cliente" value="<?= htmlspecialchars($codCliente) ?>"
                    placeholder="A1_COD, ex.: 000123" autocomplete="off">
            </label>
            <label>Filial
                <input type="text" name="filial" value="<?= htmlspecialchars($filial) ?>" maxlength="4" required>
            </label>
            <label>Itens por pagina
                <input type="number" name="per_page" value="<?= (int) $perPage ?>" min="10" max="200">
            </label>
            <label>Periodo de
                <input type="date" name="emissao_de" value="<?= htmlspecialchars($emissaoDe) ?>" min="<?= htmlspecialchars($dataCorte) ?>" required>
            </label>
            <label>Periodo ate
                <input type="date" name="emissao_ate" value="<?= htmlspecialchars($emissaoAte) ?>" required>
            </label>
            <label>Marketplace (opcional)
                <select name="marketplace">
                    <option value="">Todos</option>
                    <?php foreach ($marketplaceOptions as $opt): ?>
                        <option value="<?= htmlspecialchars($opt) ?>"<?= $marketplace === $opt ? ' selected' : '' ?>>
                            <?= htmlspecialchars($opt) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label style="flex-direction:row;align-items:center;gap:8px;margin-top:28px;">
                <input type="checkbox" name="somente_ativos" value="1"<?= $somenteAtivos ? ' checked' : '' ?>>
                Ocultar pedidos excluídos no Protheus (D_E_L_E_T_)
            </label>
        </div>
        <p style="font-size:.85rem;color:#64748b;margin:0 0 10px;">
            O periodo considera a <strong>data do pedido</strong> no SC5 ou, se ja houver NF, a data de emissao da nota.
            Pedidos sem nota aparecem com NF em branco. Por padrao, <strong>cancelados/excluidos</strong> tambem aparecem na grade.
            Basta um dos dois: CPF/CNPJ ou codigo do cliente. Varios codigos podem ser separados por virgula.
        </p>
        <div class="filter-actions">
            <button type="submit" name="filtrar" value="1" class="btn-primary">Buscar pedidos</button>
            <?php if ($cpfCnpj !== '' || $codCliente !== ''): ?>
                <a class="btn-secondary" href="<?= htmlspecialchars(protheus_rastreio_doc_query(['export' => 'xlsx'])) ?>">Exportar XLSX</a>
            <?php endif; ?>
        </div>
    </form>

    <?php if ($shouldQuery): ?>
        <?php
        try {
            echo '<p class="msg ok" id="protheus-rastreio-loading">Consultando Protheus… aguarde.</p>';
            if (function_exists('flush')) {
                flush();
            }
            $result = $monitorService->listRastreioPorCpfCnpj(
                $filial,
                $emissaoDe,
                $emissaoAte,
                $cpfCnpj,
                $page,
                $perPage,
                $marketplace,
                $somenteAtivos,
                $codCliente
            );
            $feedback = null;
        } catch (Throwable $exception) {
            $result = null;
            $feedback = $exception->getMessage();
            $feedbackClass = 'err';
        }
        echo '<script>var _rl=document.getElementById("protheus-rastreio-loading");if(_rl)_rl.remove();</script>';
        ?>

        <?php if ($feedback !== null): ?>
            <p class="msg <?= htmlspecialchars($feedbackClass) ?>"><?= htmlspecialchars($feedback) ?></p>
        <?php elseif ($result !== null): ?>
            <?php
            $schemaNotes = is_array($result['schema_notes'] ?? null) ? $result['schema_notes'] : [];
            $cpfsBuscados = is_array($result['cpfs_buscados'] ?? null) ? $result['cpfs_buscados'] : [];
            ?>
            <?php if ($schemaNotes !== []): ?>
                <div class="msg" style="background:#fff7ed;border-color:#fdba74;color:#9a3412;">
                    <?php foreach ($schemaNotes as $note): ?>
                        <div><?= htmlspecialchars((string) $note) ?></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <p class="msg ok" style="margin-top:12px;">
                <?php if ($cpfsBuscados !== []): ?>
                    Documento(s): <strong><?= htmlspecialchars(implode(', ', $cpfsBuscados)) ?></strong>
                <?php endif; ?>
                <?php if ($codCliente !== ''): ?>
                    <?= $cpfsBuscados !== [] ? ' · ' : '' ?>
                    Codigo(s) cliente: <strong><?= htmlspecialchars($codCliente) ?></strong>
                <?php endif; ?>
                — <strong><?= (int) ($result['total'] ?? 0) ?></strong> pedido(s) encontrado(s).
            </p>

            <div class="table-wrap">
                <table class="protheus-table">
                    <thead>
                        <tr>
                            <th class="col-row-num">#</th>
                            <?php foreach ($columns as $label): ?>
                                <th><?= htmlspecialchars($label) ?></th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (($result['rows'] ?? []) === []): ?>
                            <tr><td colspan="<?= count($columns) + 1 ?>">Nenhum pedido neste periodo para o filtro informado.</td></tr>
                        <?php else: ?>
                            <?php foreach ($result['rows'] as $rowIndex => $row): ?>
                                <?php
                                $row = is_array($row) ? $row : [];
                                $alertClass = $monitorService->rastreioRowAlertClass($row);
                                ?>
                                <tr class="<?= htmlspecialchars($alertClass) ?>">
                                    <td class="col-row-num"><?= (int) ($rowIndex + 1) ?></td>
                                    <?php foreach (array_keys($columns) as $key): ?>
                                        <td><?= $monitorService->displayCellHtml((string) $key, $row[$key] ?? null) ?></td>
                                    <?php endforeach; ?>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <?php if ((int) ($result['total_pages'] ?? 1) > 1): ?>
                <nav class="pagination">
                    <?php if ($page > 1): ?>
                        <a href="<?= htmlspecialchars(protheus_rastreio_doc_query(['p' => (string) ($page - 1)])) ?>">&laquo; Anterior</a>
                    <?php endif; ?>
                    <span>Pagina <?= (int) $page ?> / <?= (int) ($result['total_pages'] ?? 1) ?></span>
                    <?php if ($page < (int) ($result['total_pages'] ?? 1)): ?>
                        <a href="<?= htmlspecialchars(protheus_rastreio_doc_query(['p' => (string) ($page + 1)])) ?>">Proxima &raquo;</a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    <?php else: ?>
        <p class="msg ok" style="margin-top:12px;">Informe o CPF/CNPJ ou o codigo do cliente e clique em <strong>Buscar pedidos</strong>.</p>
    <?php endif; ?>
</section>