<?php

$title = 'Abrir no aplicativo';
$active = 'documents';
$target = 'newdoc://open/' . (int) $documentId;
?>
<meta http-equiv="refresh" content="0;url=<?= h($target) ?>">
<div class="page-heading">
    <div>
        <a class="back-link" href="/documentos">← Voltar aos documentos</a>
        <span class="eyebrow">HELPER LOCAL</span>
        <h1>Abrindo no aplicativo…</h1>
        <p class="page-subtitle">O NewDOC Helper foi acionado para abrir <strong><?= h($filename) ?></strong>. A autorização vale por 60 segundos e só pode ser usada uma vez.</p>
    </div>
</div>
<section class="panel">
    <div class="panel-heading"><div><h2>Se nada abrir</h2><p>Confirme que o helper está instalado e pareado neste computador e que o navegador permitiu abrir o NewDOC Helper.</p></div>
        <a class="button button-primary" href="<?= h($target) ?>">Tentar de novo</a>
    </div>
    <p class="empty-inline">Na primeira vez em cada computador, o helper pede e-mail e senha uma única vez para parear a máquina. Depois disso, ele apenas confere se você está logado aqui e autorizado a abrir o arquivo.</p>
</section>
