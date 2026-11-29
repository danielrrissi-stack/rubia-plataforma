/*
 * Calculadora da meta de peso (sem scripts inline). Peso atual e obrigatorio; dos outros tres
 * (fator semanal %, meses, peso final) preenche-se dois e o terceiro e calculado.
 * Fator = variacao semanal sobre o peso da semana (composto): Pf = P0 * (1 - f)^semanas.
 * Ex.: 100 kg -> 80 kg a 0,7%/semana = 32 semanas = 7 meses e 11 dias.
 */
(function () {
  'use strict';
  var root = document.getElementById('calc-meta');
  if (!root) { return; }
  var DAYS_PER_MONTH = 30.4375;
  var form = root.closest('form');
  var f = {
    fator: root.querySelector('[name=calc_fator]'),
    meses: root.querySelector('[name=calc_meses]'),
    atual: root.querySelector('[name=calc_atual]'),
    final: root.querySelector('[name=calc_final]')
  };
  var out = root.querySelector('[data-role=resultado]');
  var useBtn = root.querySelector('[data-role=usar]');
  var maxYmd = root.getAttribute('data-max');
  // os dois ultimos campos digitados (o terceiro e o calculado); o fator ja vem preenchido
  var edited = ['fator'];
  var result = null;

  function parse(el) {
    var s = String(el.value).trim().replace(/\s/g, '');
    if (s === '') { return null; }
    if (s.indexOf(',') >= 0) { s = s.replace(/\./g, '').replace(',', '.'); }
    var v = Number(s);
    return isFinite(v) ? v : NaN;
  }
  function fmt(v, d) { return v.toFixed(d).replace('.', ','); }
  function plural(n, um, varios) { return n + ' ' + (n === 1 ? um : varios); }
  function addDays(days) {
    var d = new Date();
    d = new Date(Date.UTC(d.getFullYear(), d.getMonth(), d.getDate() + days));
    function two(n) { return (n < 10 ? '0' : '') + n; }
    return d.getUTCFullYear() + '-' + two(d.getUTCMonth() + 1) + '-' + two(d.getUTCDate());
  }
  function br(ymd) { var p = ymd.split('-'); return p[2] + '/' + p[1] + '/' + p[0]; }
  function duration(days) {
    var m = Math.floor(days / DAYS_PER_MONTH + 1e-9);
    var d = Math.round(days - m * DAYS_PER_MONTH);
    if (d >= 30) { m += 1; d = 0; }
    var parts = [];
    if (m > 0) { parts.push(plural(m, 'mês', 'meses')); }
    if (d > 0 || m === 0) { parts.push(plural(d, 'dia', 'dias')); }
    return parts.join(' e ');
  }
  function show(text, ok) {
    out.textContent = text;
    useBtn.hidden = !ok;
  }

  function calc() {
    result = null;
    var target = ['fator', 'meses', 'final'].filter(function (k) { return edited.indexOf(k) < 0; })[0];
    Object.keys(f).forEach(function (k) { f[k].classList.toggle('calculado', k === target); });
    var p0 = parse(f.atual);
    if (p0 === null || isNaN(p0) || p0 <= 0) { show('Informe o peso atual.', false); return; }
    var v = { fator: parse(f.fator), meses: parse(f.meses), final: parse(f.final) };
    var need = ['fator', 'meses', 'final'].filter(function (k) { return k !== target; }).filter(function (k) { return v[k] === null || isNaN(v[k]) || v[k] <= 0; });
    if (need.length) { show('Preencha dois destes: fator semanal, número de meses, peso final.', false); return; }
    if (target !== 'fator' && v.fator >= 100) { show('O fator semanal deve ser menor que 100%.', false); return; }

    var weeks, days, pf, rate;
    if (target === 'meses') {
      pf = v.final;
      if (Math.abs(pf - p0) < 0.05) { show('O peso final deve ser diferente do atual.', false); return; }
      var dir = pf < p0 ? -1 : 1;
      weeks = Math.ceil(Math.log(pf / p0) / Math.log(1 + dir * v.fator / 100) - 1e-9);
      days = weeks * 7;
      rate = v.fator;
      f.meses.value = fmt(days / DAYS_PER_MONTH, 1);
    } else {
      days = Math.round(v.meses * DAYS_PER_MONTH);
      weeks = days / 7;
      if (target === 'final') {
        rate = v.fator;
        pf = p0 * Math.pow(1 - rate / 100, weeks);
        f.final.value = fmt(pf, 1);
      } else {
        pf = v.final;
        rate = Math.abs(1 - Math.pow(pf / p0, 1 / weeks)) * 100;
        f.fator.value = fmt(rate, 2);
      }
    }
    var prazo = addDays(days);
    var wk = Math.round(weeks);
    var text = (pf < p0 ? 'Perda' : 'Ganho') + ' de ' + fmt(Math.abs(p0 - pf), 1) + ' kg (de ' + fmt(p0, 1) + ' para ' + fmt(pf, 1)
      + ' kg) a ' + fmt(rate, 2) + '% por semana: ' + duration(days) + ' (' + plural(wk, 'semana', 'semanas') + '). Prazo: ' + br(prazo) + '.';
    if (maxYmd && prazo > maxYmd) { show(text + ' Passa do limite de prazo (' + br(maxYmd) + ').', false); return; }
    result = { prazo: prazo, final: pf };
    show(text, true);
  }

  ['fator', 'meses', 'final'].forEach(function (k) {
    f[k].addEventListener('input', function () {
      edited = [k].concat(edited.filter(function (e) { return e !== k; })).slice(0, 2);
      calc();
    });
  });
  f.atual.addEventListener('input', calc);

  useBtn.addEventListener('click', function () {
    if (!result) { return; }
    form.querySelector('[name=prazo]').value = result.prazo;
    var tipo = form.querySelector('[name=tipo]:checked');
    var kind = tipo ? tipo.value : root.getAttribute('data-kind');
    if (kind === 'peso') { form.querySelector('[name=alvo]').value = fmt(result.final, 1); }
  });

  calc();
})();
