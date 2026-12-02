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
$mesMin = date('Y-m', strtotime($dataCorte));
$mes = trim((string) ($req['mes'] ?? date('Y-m')));
$marketplace = trim((string) ($req['marketplace'] ?? ''));
$somenteAtivos = ($_POST['somente_ativos'] ?? $_GET['somente_ativos'] ?? '0') === '1';
$incluirUmPedido = ($_POST['incluir_um_pedido'] ?? $_GET['incluir_um_pedido'] ?? '0') === '1';
$somenteDuplicados = !$incluirUmPedido;
$shouldQuery = isset($req['filtrar']);

if ($mes === '' || !preg_match('/^\d{4}-\d{2}$/', $mes)) {
    $mes = date('Y-m');
}
if ($mes < $mesMin) {
    $mes = $mesMin;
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

function protheus_rastreio_mes_query(array $overrides = []): string
{
    global $baseUrl, $filial, $mes, $marketplace, $somenteAtivos, $incluirUmPedido;

    $params = array_merge([
        'page' => 'protheus-rastreio-mes',
        'filial' => $filial,
        'mes' => $mes,
        'marketplace' => $marketplace,
        'somente_ativos' => $somenteAtivos ? '1' : '0',
        'incluir_um_pedido' => $incluirUmPedido ? '1' : '0',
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
        .filter-actions { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; margin-top: 8px; }
        .table-wrap { overflow-x: auto; margin-top: 12px; }
        .protheus-table { width: 100%; border-collapse: collapse; font-size: .82rem; }
        .protheus-table th, .protheus-table td { border-bottom: 1px solid #e2e8f0; padding: 8px 10px; text-align: left; vertical-align: top; }
        .protheus-table th { background: #f1f5f9; position: sticky; top: 0; }
        .col-row-num { width: 42px; color: #64748b; }
        tr.row-alert-cancelado { background: #fef2f2 !important; }
        .protheus-legend .legend-item { display: inline-block; padding: 4px 10px; border-radius: 6px; font-size: .82rem; }
        .protheus-legend .legend-cancelado { background: #fecaca; color: #991b1b; }
        .cpf-group { margin-top: 18px; border: 1px solid #e2e8f0; border-radius: 10px; overflow: hidden; }
        .cpf-group-header {
            display: flex;
            flex-wrap: wrap;
            gap: 8px 16px;
            align-items: baseline;
            padding: 12px 14px;
            background: linear-gradient(180deg, #f8fafc, #f1f5f9);
            border-bottom: 1px solid #e2e8f0;
            font-size: .9rem;
        }
        .cpf-group-header strong { color: #0f172a; }
        .cpf-group-header .cpf-group-cliente {
            flex: 1 1 100%;
            font-size: .95rem;
            color: #1e293b;
        }
        .cpf-group-header .cpf-group-cliente-label {
            font-weight: 600;
            color: #64748b;
            margin-right: 6px;
        }
        .cpf-group-header .cpf-group-cliente-name {
            font-weight: 700;
            color: #0f172a;
        }
        .cpf-group-header .badge-count {
            background: #0ea5e9;
            color: #fff;
            font-size: .75rem;
            padding: 2px 8px;
            border-radius: 999px;
            font-weight: 700;
        }
        .cpf-group-header .badge-count.badge-count-multi {
            background: #dc2626;
            color: #fff;
            box-shadow: 0 0 0 1px #b91c1c;
        }
        .cpf-group.cpf-group-multi { border-color: #fecaca; }
        .cpf-group.cpf-group-multi .cpf-group-header { background: linear-gradient(180deg, #fef2f2, #fee2e2); }
        .cpf-group-header .sku-compare-badge {
            font-size: .78rem;
            font-weight: 700;
            padding: 3px 10px;
            border-radius: 6px;
        }
        .sku-compare-badge.same { background: #dcfce7; color: #166534; }
        .sku-compare-badge.different { background: #ffedd5; color: #c2410c; }
        .sku-compare-badge.empty { background: #f1f5f9; color: #64748b; }
        .sku-compare-detail { flex: 1 1 100%; font-size: .8rem; color: #475569; margin-top: 4px; }
        .sku-compare-detail ul { margin: 6px 0 0; padding-left: 18px; }
        .col-skus { min-width: 140px; font-size: .78rem; }
        .cpf-group .table-wrap { margin-top: 0; }
        @media (max-width: 900px) {
            .protheus-filters .filter-grid { grid-template-columns: 1fr 1fr; }
        }
    </style>

    <h1>Rastreio por mês — pedidos duplicados (CPF)</h1>
    <p>
        Por padrão mostra somente clientes com <strong>mais de um pedido</strong> no mês (mesmo CPF/CNPJ),
        com conferência de SKU entre pedidos. Consulta otimizada para não travar o SQL Server.
    </p>
    <p style="font-size:.88rem;">
        <a href="<?= htmlspecialchars(portal_wct_public_path($baseUrl, 'index.php?page=protheus-rastreio-dia')) ?>">Rastreio por dia</a>
        ·
        <a href="<?= htmlspecialchars(portal_wct_public_path($baseUrl, 'index.php?page=protheus-rastreio-documento')) ?>">Rastreio por CPF/CNPJ</a>
    </p>
    <div class="protheus-legend" style="margin:12px 0;display:flex;flex-wrap:wrap;gap:8px;">
        <span class="legend-item legend-cancelado">Pedido excluído / NF negada</span>
        <span class="legend-item" style="background:#dc2626;color:#fff;">Mais de um pedido no mês (CPF)</span>
        <span class="legend-item sku-compare-badge same">Mesmos SKUs entre pedidos</span>
        <span class="legend-item sku-compare-badge different">SKUs diferentes</span>
    </div>
    <p style="font-size:.9rem;color:#64748b;">
        Data de corte (config): <strong><?= htmlspecialchars(date('d/m/Y', strtotime($dataCorte))) ?></strong>
    </p>

    <?php if ($feedback !== null && !$shouldQuery): ?>
        <p class="msg <?= htmlspecialchars($feedbackClass) ?>"><?= htmlspecialchars($feedback) ?></p>
    <?php endif; ?>

    <form method="post" class="protheus-filters">
        <input type="hidden" name="page" value="protheus-rastreio-mes">
        <div class="filter-grid">
            <label>Mês <span style="color:#dc2626;">*</span>
                <input type="month" name="mes" value="<?= htmlspecialchars($mes) ?>" min="<?= htmlspecialchars($mesMin) ?>" required>
            </label>
            <label>Filial
                <input type="text" name="filial" value="<?= htmlspecialchars($filial) ?>" maxlength="4" required>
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
                Ocultar pedidos excluídos no Protheus
            </label>
            <label style="flex-direction:row;align-items:center;gap:8px;margin-top:28px;">
                <input type="checkbox" name="incluir_um_pedido" value="1"<?= $incluirUmPedido ? ' checked' : '' ?>>
                Incluir clientes com apenas 1 pedido (consulta pesada)
            </label>
        </div>
        <div class="filter-actions">
            <button type="submit" name="filtrar" value="1" class="btn-primary">Listar duplicados do mês</button>
            <?php if ($shouldQuery): ?>
                <a class="btn-secondary" href="<?= htmlspecialchars(protheus_rastreio_mes_query(['export' => 'xlsx'])) ?>">Exportar XLSX</a>
            <?php endif; ?>
        </div>
    </form>

    <?php if ($shouldQuery): ?>
        <?php
        try {
            echo '<p class="msg ok" id="protheus-rastreio-mes-loading">Consultando Protheus… aguarde.</p>';
            if (function_exists('flush')) {
                flush();
            }
            $result = $monitorService->listRastreioPorMesAgrupadoCpf(
                $filial,
                $mes,
                $dataCorte,
                $marketplace,
                $somenteAtivos,
                $somenteDuplicados
            );
            $feedback = null;
        } catch (Throwable $exception) {
            $result = null;
            $feedback = $exception->getMessage();
            $feedbackClass = 'err';
        }
        echo '<script>var _rm=document.getElementById("protheus-rastreio-mes-loading");if(_rm)_rm.remove();</script>';
        ?>

        <?php if ($feedback !== null): ?>
            <p class="msg <?= htmlspecialchars($feedbackClass) ?>"><?= htmlspecialchars($feedback) ?></p>
        <?php elseif ($result !== null): ?>
            <?php
            $schemaNotes = is_array($result['schema_notes'] ?? null) ? $result['schema_notes'] : [];
            $groups = is_array($result['groups'] ?? null) ? $result['groups'] : [];
            $periodoDe = (string) ($result['emissao_de'] ?? '');
            $periodoAte = (string) ($result['emissao_ate'] ?? '');
            ?>
            <?php if ($schemaNotes !== []): ?>
                <div class="msg" style="background:#fff7ed;border-color:#fdba74;color:#9a3412;">
                    <?php foreach ($schemaNotes as $note): ?>
                        <div><?= htmlspecialchars((string) $note) ?></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <p class="msg ok" style="margin-top:12px;">
                Mês <strong><?= htmlspecialchars($mes) ?></strong>
                <?php if ($periodoDe !== '' && $periodoAte !== ''): ?>
                    (<?= htmlspecialchars(date('d/m/Y', strtotime($periodoDe))) ?>
                    a <?= htmlspecialchars(date('d/m/Y', strtotime($periodoAte))) ?>)
                <?php endif; ?>
                — filial <strong><?= htmlspecialchars($filial) ?></strong>
                — <strong><?= (int) ($result['total_grupos'] ?? 0) ?></strong> cliente(s),
                <strong><?= (int) ($result['total'] ?? 0) ?></strong> pedido(s).
            </p>
            <?php if (!empty($result['truncated'])): ?>
                <p class="msg" style="background:#fef9c3;border-color:#facc15;color:#854d0e;">
                    Exibindo somente os primeiros 3.000 pedidos do mês. Refine o marketplace ou use exportação com filtro.
                </p>
            <?php endif; ?>

            <?php if ($groups === []): ?>
                <p class="msg ok">Nenhum CPF com mais de um pedido neste mês<?= $incluirUmPedido ? '' : ' (modo duplicados)' ?>.</p>
            <?php else: ?>
                <?php foreach ($groups as $group): ?>
                    <?php
                    $group = is_array($group) ? $group : [];
                    $groupRows = is_array($group['rows'] ?? null) ? $group['rows'] : [];
                    $pedidoCount = (int) ($group['pedido_count'] ?? count($groupRows));
                    $multiPedidos = $pedidoCount > 1;
                    $pedidoLabel = $pedidoCount === 1 ? '1 pedido' : $pedidoCount . ' pedidos';
                    $nomeCliente = trim((string) ($group['razao_social'] ?? ''));
                    if ($nomeCliente === '' && $groupRows !== []) {
                        $nomeCliente = trim((string) ($groupRows[0]['RAZAO_SOCIAL'] ?? ''));
                    }
                    $linkDe = $periodoDe !== '' ? $periodoDe : ($mes . '-01');
                    $linkAte = $periodoAte !== '' ? $periodoAte : $linkDe;
                    $skuCode = (string) ($group['sku_compare_code'] ?? '');
                    $skuLabel = trim((string) ($group['sku_compare_label'] ?? ''));
                    ?>
                    <section class="cpf-group<?= $multiPedidos ? ' cpf-group-multi' : '' ?>">
                        <header class="cpf-group-header">
                            <span class="cpf-group-cliente">
                                <span class="cpf-group-cliente-label">Nome do cliente:</span>
                                <?php if ($nomeCliente !== ''): ?>
                                    <span class="cpf-group-cliente-name"><?= htmlspecialchars($nomeCliente) ?></span>
                                <?php else: ?>
                                    <em style="font-weight:500;color:#94a3b8;">Não informado no cadastro (SA1)</em>
                                <?php endif; ?>
                            </span>
                            <strong><?= htmlspecialchars((string) ($group['cpf_cnpj'] ?? '')) ?></strong>
                            <span class="badge-count<?= $multiPedidos ? ' badge-count-multi' : '' ?>"><?= htmlspecialchars($pedidoLabel) ?></span>
                            <?php if ($multiPedidos && $skuLabel !== ''): ?>
                                <span class="sku-compare-badge <?= htmlspecialchars($skuCode) ?>"><?= htmlspecialchars($skuLabel) ?></span>
                            <?php endif; ?>
                            <?php if ($skuCode === 'same' && trim((string) ($group['sku_compare_skus'] ?? '')) !== ''): ?>
                                <span class="sku-compare-detail">Itens: <?= htmlspecialchars((string) $group['sku_compare_skus']) ?></span>
                            <?php endif; ?>
                            <?php if ($skuCode === 'different' && is_array($group['sku_compare_pedidos'] ?? null)): ?>
                                <div class="sku-compare-detail">
                                    Detalhe por pedido:
                                    <ul>
                                        <?php foreach ($group['sku_compare_pedidos'] as $skuPed): ?>
                                            <?php
                                            $skuPed = is_array($skuPed) ? $skuPed : [];
                                            $ref = trim((string) ($skuPed['ped_mkp'] ?? ''));
                                            if ($ref === '') {
                                                $ref = 'Protheus ' . trim((string) ($skuPed['pedido'] ?? ''));
                                            }
                                            $skusTxt = trim((string) ($skuPed['skus'] ?? ''));
                                            ?>
                                            <li>
                                                <strong><?= htmlspecialchars($ref) ?></strong>:
                                                <?= $skusTxt !== '' ? htmlspecialchars($skusTxt) : '<em>sem SKU no SC6</em>' ?>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                            <?php endif; ?>
                            <a style="font-size:.8rem;" href="<?= htmlspecialchars(portal_wct_public_path($baseUrl, 'index.php?' . http_build_query([
                                'page' => 'protheus-rastreio-documento',
                                'filial' => $filial,
                                'emissao_de' => $linkDe,
                                'emissao_ate' => $linkAte,
                                'cpf_cnpj' => (string) ($group['cpf_cnpj'] ?? ''),
                                'somente_ativos' => $somenteAtivos ? '1' : '0',
                                'filtrar' => '1',
                            ]))) ?>">Abrir rastreio deste CPF no mês</a>
                        </header>
                        <div class="table-wrap">
                            <table class="protheus-table">
                                <thead>
                                    <tr>
                                        <th class="col-row-num">#</th>
                                        <?php foreach ($columns as $key => $label): ?>
                                            <?php if ($key === 'CPF_CNPJ') {
                                                continue;
                                            } ?>
                                            <th><?= htmlspecialchars($label) ?></th>
                                        <?php endforeach; ?>
                                        <th class="col-skus">SKUs do pedido (SC6)</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($groupRows as $rowIndex => $row): ?>
                                        <?php
                                        $row = is_array($row) ? $row : [];
                                        $alertClass = $monitorService->rastreioRowAlertClass($row);
                                        ?>
                                        <tr class="<?= htmlspecialchars($alertClass) ?>">
                                            <td class="col-row-num"><?= (int) ($rowIndex + 1) ?></td>
                                            <?php foreach (array_keys($columns) as $key): ?>
                                                <?php if ($key === 'CPF_CNPJ') {
                                                    continue;
                                                } ?>
                                                <td><?= $monitorService->displayCellHtml((string) $key, $row[$key] ?? null) ?></td>
                                            <?php endforeach; ?>
                                            <td class="col-skus"><?php
                                                $skusPed = trim((string) ($row['SKUS_PEDIDO'] ?? ''));
                                                echo $skusPed !== ''
                                                    ? htmlspecialchars($skusPed)
                                                    : '<span style="color:#94a3b8;">—</span>';
                                            ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </section>
                <?php endforeach; ?>
            <?php endif; ?>
        <?php endif; ?>
    <?php else: ?>
        <p class="msg ok" style="margin-top:12px;">Escolha o <strong>mês</strong> e clique em <strong>Listar duplicados do mês</strong>.</p>
    <?php endif; ?>
</section>