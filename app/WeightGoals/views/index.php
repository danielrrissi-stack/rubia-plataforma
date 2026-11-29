<?php
/** @var array $patient @var string[] $errors @var array $values @var array $card @var list<string> $allowed @var array $starts @var ?string $zLimit @var list<array> $history @var ?array $weightNow @var ?array $lastHeight @var bool $needToday @var string $today */
use App\WeightGoals\WeightGoalKind;
use App\WeightGoals\WeightGoalPoints;
use App\WeightGoals\WeightGoalProgress;

$pid = (int) $patient['id'];
$g = $card['goal'];
$fmtV = static function (float $v, string $kind): string {
    return $kind === 'peso' ? fmt_num($v, 1) . ' kg' : ($v > 0 ? '+' : '') . fmt_num($v, 2);
};
$reasons = ['substituida' => 'substituída', 'encerrada' => 'encerrada'];
?>
<h1>Meta de peso — <?= e($patient['social_name'] ?: $patient['full_name']) ?></h1>
<p><a href="<?= e(url('/pacientes/' . $pid)) ?>">&larr; Voltar ao paciente</a>
  · <a href="<?= e(url('/pacientes/' . $pid . '/crescimento')) ?>">Medições</a></p>
<p class="ajuda">Só a equipe vê esta meta. Ela não aparece para a família nem para a criança.</p>
<?php if ($errors !== []): ?>
  <div class="aviso aviso-erro" role="alert"><ul><?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<?php $wg = $card; $wgLink = false; include __DIR__ . '/_card.php'; ?>

<?php if ($g !== null): $kind = (string) $g['kind']; $pr = $card['progress']; ?>
<section class="cartao" aria-labelledby="h-grafico">
  <h2 id="h-grafico">Evolução</h2>
  <div id="weight-goal-chart" class="weight-goal-chart" data-url="<?= e(url('/pacientes/' . $pid . '/meta-peso.json')) ?>">
    <div class="grafico"><canvas role="img" aria-label="Gráfico da meta de peso: <?= e(WeightGoalProgress::LABELS[$pr['status']]) ?>"></canvas></div>
    <p class="ajuda" data-role="msg" role="status"></p>
  </div>
  <p class="ajuda">Pontos: medições (em cinza, as de até <?= WeightGoalPoints::PRIOR_MONTHS ?> meses antes da partida desta meta). Tracejado: caminho combinado até o alvo<?= $kind === 'peso' ? ' (curva: o peso cai a mesma porcentagem a cada semana)' : '' ?>. A linha de tendência aparece a partir da 5ª medição, contando as anteriores.</p>
  <table class="tabela">
    <thead><tr><th scope="col">Data</th><th scope="col"><?= $kind === 'peso' ? 'Peso' : 'Escore-z do IMC' ?></th><th scope="col"><?= $kind === 'peso' ? 'IMC' : 'Peso' ?></th><th scope="col">Diferença do caminho</th></tr></thead>
    <tbody>
    <?php foreach (array_reverse($card['points']) as $p): $exp = WeightGoalProgress::expected($g, $p['on']); $d = $p['value'] - $exp; ?>
      <tr><td><?= e(fmt_date($p['on'])) ?><?php if ($p['source'] === 'familia'): ?> <span class="selo selo-familia">família</span><?php endif; ?></td>
        <td><?= e($fmtV($p['value'], $kind)) ?></td>
        <td><?= $kind === 'peso' ? e($p['bmi'] === null ? '—' : fmt_num($p['bmi'], 1)) : e(fmt_num($p['weight'], 1) . ' kg') ?></td>
        <td><?= e(($d > 0 ? '+' : '') . ($kind === 'peso' ? fmt_num($d, 1) . ' kg' : fmt_num($d, 2))) ?></td></tr>
    <?php endforeach; ?>
    <?php foreach (array_reverse($card['prior']) as $p): ?>
      <tr class="linha-anterior"><td><?= e(fmt_date($p['on'])) ?> <span class="selo">antes da meta</span><?php if ($p['source'] === 'familia'): ?> <span class="selo selo-familia">família</span><?php endif; ?></td>
        <td><?= e($fmtV($p['value'], $kind)) ?></td>
        <td><?= $kind === 'peso' ? e($p['bmi'] === null ? '—' : fmt_num($p['bmi'], 1)) : e(fmt_num($p['weight'], 1) . ' kg') ?></td>
        <td>—</td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php if ($card['kg'] !== null): $kg = $card['kg']; $kgRate = WeightGoalProgress::weeklyRate($kg['goal']); ?>
  <h3 id="h-grafico-kg">Peso (kg)</h3>
  <p class="ajuda">Mesma meta vista em kg, com as regras da meta de adulto: de <?= e(fmt_num((float) $kg['goal']['start_value'], 1)) ?> kg
    a <?= e(fmt_num((float) $kg['goal']['target_value'], 1)) ?> kg até <?= e(fmt_date((string) $g['target_date'])) ?><?php if ($kgRate !== null): ?>
    (<?= $kgRate >= 0 ? 'perda' : 'ganho' ?> de <?= e(fmt_num(abs($kgRate) * 100, 2)) ?>% por semana)<?php endif; ?>.</p>
  <div id="weight-goal-chart-kg" class="weight-goal-chart" data-url="<?= e(url('/pacientes/' . $pid . '/meta-peso.json?escala=kg')) ?>">
    <div class="grafico"><canvas role="img" aria-label="Gráfico do peso: <?= e(WeightGoalProgress::LABELS[$kg['progress']['status']]) ?>"></canvas></div>
    <p class="ajuda" data-role="msg" role="status"></p>
  </div>
  <?php $kgt = WeightGoalProgress::trendText($kg['progress']); if ($kgt !== null): ?><p class="ajuda"><?= e($kgt) ?></p><?php endif; ?>
  <?php endif; ?>
  <?php if ($card['canEdit']): ?>
  <form method="post" action="<?= e(url('/pacientes/' . $pid . '/meta-peso/encerrar')) ?>" data-confirm="Encerrar a meta de peso? Ela continua no histórico.">
    <?= csrf_field() ?><input type="hidden" name="meta" value="<?= e((string) $g['id']) ?>">
    <button type="submit" class="btn btn-quiet">Encerrar meta</button>
  </form>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($card['canEdit']): ?>
<section class="cartao" aria-labelledby="h-definir">
  <h2 id="h-definir"><?= $g === null ? 'Definir meta' : 'Trocar meta' ?></h2>
  <?php if ($g !== null): ?><p class="ajuda">A meta atual será encerrada como "substituída" e continua no histórico.</p><?php endif; ?>
  <form method="post" action="<?= e(url('/pacientes/' . $pid . '/meta-peso')) ?>">
    <?= csrf_field() ?>
    <?php if (count($allowed) === 2): ?>
      <fieldset><legend>Tipo de meta</legend>
      <?php foreach ($allowed as $k): ?>
        <label><input type="radio" name="tipo" value="<?= e($k) ?>" <?= ($values['tipo'] === $k || ($values['tipo'] === '' && $k === WeightGoalKind::IMC_Z)) ? 'checked' : '' ?>> <?= e(WeightGoalKind::LABELS[$k]) ?></label>
      <?php endforeach; ?>
      </fieldset>
    <?php endif; ?>
    <?php if ($needToday): ?>
      <fieldset class="peso-hoje"><legend>Peso de hoje</legend>
        <p class="ajuda"><?= $weightNow === null ? 'Ainda não há pesagem.' : 'A última pesagem é de ' . e(fmt_date($weightNow['on'])) . ' (' . e(fmt_num($weightNow['value'], 1)) . ' kg).' ?>
          Pese o paciente hoje: este peso é a partida da meta e fica registrado nas medições.</p>
        <p><label>Peso de hoje (kg) <input name="peso_hoje" value="<?= e($values['peso_hoje'] ?? '') ?>" inputmode="decimal" required></label></p>
        <?php if (in_array(WeightGoalKind::IMC_Z, $allowed, true)): ?>
        <p><label>Altura de hoje (cm) <input name="altura_hoje" value="<?= e($values['altura_hoje'] ?? '') ?>" inputmode="decimal"></label>
          <span class="ajuda">Obrigatória na meta em escore-z do IMC<?= $lastHeight !== null ? '; última: ' . e(fmt_num($lastHeight['cm'], 1)) . ' cm em ' . e(fmt_date($lastHeight['on'])) : '' ?>.</span></p>
        <?php endif; ?>
      </fieldset>
    <?php else: ?>
    <?php foreach ($starts as $k => $s): if ($s === null) { continue; } ?>
      <p class="ajuda">Partida<?= count($allowed) === 2 ? ' (' . e(WeightGoalKind::LABELS[$k]) . ')' : '' ?>: <?= e($fmtV($s['value'], $k)) ?> em <?= e(fmt_date($s['on'])) ?> (última medição).</p>
    <?php endforeach; ?>
    <?php endif; ?>
    <fieldset id="calc-meta" class="calc-meta" data-kind="<?= e(count($allowed) === 1 ? $allowed[0] : '') ?>" data-start="<?= e($needToday ? $today : ($weightNow['on'] ?? '')) ?>" data-max="<?= e((new \DateTimeImmutable('today'))->modify('+5 years')->format('Y-m-d')) ?>">
      <legend>Calculadora</legend>
      <p class="ajuda">Informe o peso atual e preencha dois dos outros três campos; o terceiro é calculado. O fator é a variação semanal sobre o peso de cada semana. O prazo conta a partir da partida da meta (a pesagem de hoje ou a última medição).</p>
      <p><label>Peso atual (kg) <input name="calc_atual" value="<?= e($needToday ? ($values['peso_hoje'] ?? '') : ($weightNow === null ? '' : fmt_num($weightNow['value'], 1))) ?>" inputmode="decimal" form="calc-sem-envio"></label>
        <?php if ($needToday): ?><span class="ajuda">vem do peso de hoje</span><?php elseif ($weightNow !== null): ?><span class="ajuda">última medição, em <?= e(fmt_date($weightNow['on'])) ?></span><?php endif; ?></p>
      <p><label>Fator semanal (%) <input name="calc_fator" value="0,7" inputmode="decimal" form="calc-sem-envio"></label></p>
      <p><label>Número de meses <input name="calc_meses" value="" inputmode="decimal" form="calc-sem-envio"></label></p>
      <p><label>Peso final (kg) <input name="calc_final" value="" inputmode="decimal" form="calc-sem-envio"></label></p>
      <p class="ajuda" data-role="resultado" role="status" aria-live="polite"></p>
      <button type="button" class="btn btn-quiet" data-role="usar" hidden>Usar no prazo e no <?= in_array(WeightGoalKind::IMC_Z, $allowed, true) ? 'peso alvo (kg)' : 'alvo' ?></button>
    </fieldset>
    <p><label>Meta (<?= count($allowed) === 2 ? 'kg ou escore-z, conforme o tipo' : e(WeightGoalKind::LABELS[$allowed[0]]) ?>)
      <input name="alvo" value="<?= e($values['alvo']) ?>" inputmode="decimal" required></label></p>
    <?php if (in_array(WeightGoalKind::IMC_Z, $allowed, true)): ?>
    <p><label>Peso alvo (kg) <input name="peso_alvo" value="<?= e($values['peso_alvo'] ?? '') ?>" inputmode="decimal"<?= $allowed === [WeightGoalKind::IMC_Z] ? ' required' : '' ?>></label>
      <span class="ajuda"><?= count($allowed) === 2 ? 'Obrigatório na meta em escore-z. ' : '' ?>Usado no gráfico de peso, com as regras da meta de adulto (caminho em % por semana).</span></p>
    <?php endif; ?>
    <p><label>Prazo <input type="date" name="prazo" value="<?= e($values['prazo']) ?>" required></label>
      <?php if ($zLimit !== null): ?><span class="ajuda">Na meta em escore-z, o prazo vai até <?= e(fmt_date($zLimit)) ?>.</span><?php endif; ?></p>
    <p><label>Observações <textarea name="notas" maxlength="500" rows="2"><?= e($values['notas']) ?></textarea></label></p>
    <button type="submit" class="btn">Salvar meta</button>
  </form>
</section>
<?php endif; ?>

<?php if ($history !== []): ?>
<section class="cartao" aria-labelledby="h-historico"><h2 id="h-historico">Metas anteriores</h2>
  <ul>
  <?php foreach ($history as $h): $hg = $h['goal']; $hk = (string) $hg['kind']; ?>
    <li><?= e(fmt_date(substr((string) $hg['created_at'], 0, 10))) ?> a <?= e(fmt_date(substr((string) $hg['ended_at'], 0, 10))) ?>:
      alvo <?= e($fmtV((float) $hg['target_value'], $hk)) ?><?= $hg['target_weight_kg'] !== null ? ' (' . e(fmt_num((float) $hg['target_weight_kg'], 1)) . ' kg)' : '' ?> até <?= e(fmt_date((string) $hg['target_date'])) ?>
      — <?= e($reasons[$hg['end_reason']] ?? '') ?> (situação final: <?= e(WeightGoalProgress::LABELS[$h['progress']['status']]) ?>)</li>
  <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>

<script src="<?= e(url('/assets/js/confirm-submit.js')) ?>"></script>
<?php if ($card['canEdit']): ?><script src="<?= e(url('/assets/js/weight-goal-calc.js')) ?>"></script><?php endif; ?>
<?php if ($g !== null): ?>
<script src="<?= e(url('/assets/vendor/chart.umd.min.js')) ?>"></script>
<script src="<?= e(url('/assets/js/weight-goal-chart.js')) ?>"></script>
<?php endif; ?>
