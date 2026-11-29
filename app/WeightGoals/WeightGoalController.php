<?php
declare(strict_types=1);

namespace App\WeightGoals;

use App\Core\Container;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;
use App\Growth\AdultAnthropometry;
use App\Growth\Age;
use App\Support\Num;

/** Meta de peso: pagina com grafico, definir/trocar/encerrar, JSON do grafico e cartao da ficha. So equipe. */
final class WeightGoalController
{
    public function index(Request $r): Response
    {
        $user = $r->attributes['user'];
        $id = (int) $r->params['id'];
        WeightGoalAccess::authorize($user, 'view', $id, $r);
        $patient = $this->patient($id);
        Container::audit()->record((int) $user['id'], 'view', 'patients', $id, $id, null, ['section' => 'meta_peso'], $r);
        return $this->render($r, $patient, [], ['tipo' => '', 'alvo' => '', 'prazo' => '', 'notas' => '', 'peso_hoje' => '', 'altura_hoje' => '', 'peso_alvo' => '']);
    }

    public function store(Request $r): Response
    {
        $user = $r->attributes['user'];
        $id = (int) $r->params['id'];
        WeightGoalAccess::authorize($user, 'edit', $id, $r);
        $patient = $this->patient($id);
        $today = date('Y-m-d');
        $values = [
            'tipo' => (string) ($r->post['tipo'] ?? ''), 'alvo' => trim((string) ($r->post['alvo'] ?? '')),
            'prazo' => (string) ($r->post['prazo'] ?? ''), 'notas' => trim((string) ($r->post['notas'] ?? '')),
            'peso_hoje' => trim((string) ($r->post['peso_hoje'] ?? '')), 'altura_hoje' => trim((string) ($r->post['altura_hoje'] ?? '')),
            'peso_alvo' => trim((string) ($r->post['peso_alvo'] ?? '')),
        ];
        $allowed = WeightGoalKind::allowed((string) $patient['birth_date'], $today);
        $kind = $values['tipo'] !== '' ? $values['tipo'] : (count($allowed) === 1 ? $allowed[0] : '');

        // sem pesagem de hoje: o peso de hoje (e, na meta em escore-z, a altura) e obrigatorio e vira a partida
        $todayMeasure = null;
        if (self::needsTodayWeight($patient, Container::measurements()->current($id), $today)) {
            [$todayMeasure, $errors] = $this->todayMeasure($values, $kind, $patient, $today);
            if ($errors !== []) {
                return $this->render($r, $patient, $errors, $values);
            }
        }
        $goalData = function (array $measurements) use ($kind, $patient, $values): array {
            $start = in_array($kind, [WeightGoalKind::PESO, WeightGoalKind::IMC_Z], true)
                ? WeightGoalPoints::starting($kind, $patient, $measurements)
                : null;
            return [
                'kind' => $kind,
                'start_on' => $start['on'] ?? '',
                'start_value' => $start['value'] ?? null,
                'target_value' => $this->num($values['alvo']),
                'target_date' => $values['prazo'],
                'notes' => $values['notas'],
                // meta em escore-z: tambem o peso (kg) da partida e o peso alvo, para o grafico de peso
                'start_weight_kg' => $kind === WeightGoalKind::IMC_Z ? ($start['weight'] ?? null) : null,
                'target_weight_kg' => $kind === WeightGoalKind::IMC_Z ? $this->num($values['peso_alvo']) : null,
            ];
        };
        try {
            if ($todayMeasure !== null) {
                // valida a meta com a partida que o peso de hoje vai gerar, antes de gravar qualquer coisa
                $preview = array_merge(Container::measurements()->current($id), [$todayMeasure + [
                    'id' => PHP_INT_MAX, 'source' => 'equipe', 'superseded_at' => null, 'deleted_at' => null,
                    'waist_cm' => null, 'hip_cm' => null, 'head_cm' => null, 'systolic' => null, 'diastolic' => null,
                ]]);
                Container::weightGoals()->check($goalData($preview), $patient, $today);
            }
            Container::db()->transaction(function () use ($id, $patient, $todayMeasure, $today, $user, $r, $goalData): void {
                if ($todayMeasure !== null) {
                    Container::measurements()->create($id, $todayMeasure, 'equipe', (int) $user['id'], $r);
                }
                Container::weightGoals()->create($id, $goalData(Container::measurements()->current($id)), $patient, $today, (int) $user['id'], $r);
            });
        } catch (InvalidWeightGoalException $e) {
            return $this->render($r, $patient, $e->errors, $values); // nada gravado, nem o peso de hoje
        }
        Session::flash('ok', $todayMeasure !== null ? 'Peso de hoje registrado e meta de peso salva.' : 'Meta de peso salva.');
        return Response::redirect('/pacientes/' . $id . '/meta-peso');
    }

    /** A ultima pesagem vigente nao e de hoje (ou nao ha pesagem). */
    public static function needsTodayWeight(array $patient, array $measurements, string $today): bool
    {
        $last = WeightGoalPoints::starting(WeightGoalKind::PESO, $patient, $measurements);
        return $last === null || $last['on'] !== $today;
    }

    /** @return array{0:?array,1:list<string>} medida de hoje pronta para gravar, ou os erros */
    private function todayMeasure(array $values, string $kind, array $patient, string $today): array
    {
        $errors = [];
        $w = $this->num($values['peso_hoje']);
        $h = $values['altura_hoje'] === '' ? null : $this->num($values['altura_hoje']);
        if ($w === null) {
            $errors[] = 'Informe o peso de hoje: a última pesagem não é de hoje.';
        }
        if ($values['altura_hoje'] !== '' && $h === null) {
            $errors[] = 'A altura de hoje não é um número válido.';
        } elseif ($kind === WeightGoalKind::IMC_Z && $h === null) {
            $errors[] = 'Informe também a altura de hoje: a meta em escore-z do IMC precisa de peso e altura do mesmo dia.';
        }
        if ($errors !== []) {
            return [null, $errors];
        }
        $birth = (string) $patient['birth_date'];
        $data = [
            'measured_on' => $today, 'weight_kg' => $w, 'height_cm' => $h,
            'position' => $h === null ? null : (Age::months($birth, $today) >= 24 ? 'em_pe' : 'deitado'),
        ];
        $errors = \App\Growth\MeasurementRepository::validate($data, $birth, $today);
        return $errors === [] ? [$data, []] : [null, $errors];
    }

    public function end(Request $r): Response
    {
        $user = $r->attributes['user'];
        $id = (int) $r->params['id'];
        WeightGoalAccess::authorize($user, 'edit', $id, $r);
        $this->patient($id);
        $goal = Container::weightGoals()->active($id);
        if ($goal === null || (string) $goal['id'] !== (string) ($r->post['meta'] ?? '')) {
            Session::flash('erro', 'Esta meta já foi encerrada ou trocada.');
        } else {
            Container::weightGoals()->end((int) $goal['id'], (int) $user['id'], $r);
            Session::flash('ok', 'Meta de peso encerrada.');
        }
        return Response::redirect('/pacientes/' . $id . '/meta-peso');
    }

    /**
     * GET /pacientes/{id}/meta-peso.json — dados do grafico da meta ativa.
     * ?escala=kg na meta em escore-z: o grafico de peso (kg), com as regras da meta de adulto (ver kgGoal).
     * {kind, unit:"kg"|"z", points:[[ymd,value,source]], prior:[[ymd,value,source]] (antes da partida), path:[[start_on,start],(semanas...),[target_date,target]], weeklyRate:?float, target,
     *  trend:null|[[ymd,v],[ymd,v]], status, statusLabel} ou {"goal":null}.
     */
    public function data(Request $r): Response
    {
        $user = $r->attributes['user'];
        $id = (int) $r->params['id'];
        WeightGoalAccess::authorize($user, 'view', $id, $r);
        $patient = $this->patient($id);
        $goal = Container::weightGoals()->active($id);
        if ($goal !== null && ($r->query['escala'] ?? '') === 'kg') {
            $goal = self::kgGoal($goal);
        }
        if ($goal === null) {
            return Response::json(['goal' => null]);
        }
        [$points, $progress, $prior] = self::evaluate($goal, $patient, date('Y-m-d'));
        $trend = null;
        $first = $prior[0] ?? $points[0] ?? null;
        if ($progress['trend'] !== null && $first !== null) {
            $t = $progress['trend'];
            $x0 = Age::days((string) $goal['start_on'], $first['on']);
            $x1 = Age::days((string) $goal['start_on'], (string) $goal['target_date']);
            $trend = [[$first['on'], round($t['a'] + $t['b'] * $x0, 3)], [(string) $goal['target_date'], round($t['a'] + $t['b'] * $x1, 3)]];
        }
        return Response::json([
            'kind' => $goal['kind'],
            'unit' => $goal['kind'] === WeightGoalKind::PESO ? 'kg' : 'z',
            'points' => array_map(static fn (array $p): array => [$p['on'], round($p['value'], 3), $p['source']], $points),
            'prior' => array_map(static fn (array $p): array => [$p['on'], round($p['value'], 3), $p['source']], $prior),
            'path' => WeightGoalProgress::pathPoints($goal),
            'weeklyRate' => WeightGoalProgress::weeklyRate($goal),
            'target' => (float) $goal['target_value'],
            'trend' => $trend,
            'status' => $progress['status'],
            'statusLabel' => WeightGoalProgress::LABELS[$progress['status']],
        ]);
    }

    /**
     * Cartao "Meta de peso" (ficha, pagina da meta e linha do tempo). null se o usuario nao pode ver.
     * @return ?array{goal:?array, progress:?array, points:list<array>, prior:list<array>, kg:?array{goal:array,progress:array,points:list<array>,prior:list<array>}, canEdit:bool, equivalentKg:?float, targetBmi:?float, patientId:int}
     */
    public static function card(array $user, int $patientId, string $today, ?array $measurements = null): ?array
    {
        if (!WeightGoalAccess::canView($user, $patientId)) {
            return null;
        }
        $patient = Container::patients()->find($patientId);
        $goal = Container::weightGoals()->active($patientId);
        $out = ['goal' => $goal, 'progress' => null, 'points' => [], 'prior' => [], 'kg' => null, 'canEdit' => WeightGoalAccess::canEdit($user, $patientId),
            'equivalentKg' => null, 'targetBmi' => null, 'patientId' => $patientId,
            'canEvolucao' => \App\Evolution\EvolutionAccess::canView($user, $patientId)];
        if ($goal === null || $patient === null) {
            return $out;
        }
        $measurements ??= Container::measurements()->current($patientId);
        [$points, $progress, $prior] = self::evaluate($goal, $patient, $today, null, $measurements);
        $out['points'] = $points;
        $out['prior'] = $prior;
        $out['progress'] = $progress;
        $kgGoal = self::kgGoal($goal);
        if ($kgGoal !== null) {
            [$kp, $kpr, $kprior] = self::evaluate($kgGoal, $patient, $today, null, $measurements);
            $out['kg'] = ['goal' => $kgGoal, 'progress' => $kpr, 'points' => $kp, 'prior' => $kprior];
        }
        $last = null;
        foreach (array_reverse($measurements) as $m) {
            if ($m['height_cm'] !== null && $m['superseded_at'] === null && $m['deleted_at'] === null) {
                $last = $m;
                break;
            }
        }
        if ($last !== null && $goal['kind'] === WeightGoalKind::IMC_Z) {
            // idade e altura (com a correcao deitado/em pe) da propria medicao, como no escore-z
            $on = substr((string) $last['measured_on'], 0, 10);
            $height = Container::growth()->correctHeight((float) $last['height_cm'], Age::days((string) $patient['birth_date'], $on), $last['position']);
            $bmi = Container::growth()->bmiForZ((string) $patient['sex'], (string) $patient['birth_date'], $on, (float) $goal['target_value']);
            $out['equivalentKg'] = $bmi === null ? null : $bmi * ($height / 100) ** 2;
        } elseif ($last !== null) {
            $out['targetBmi'] = AdultAnthropometry::bmi((float) $goal['target_value'], (float) $last['height_cm']);
        }
        return $out;
    }

    /**
     * Meta em escore-z com peso alvo: a mesma meta vista em kg (partida, alvo e prazo em kg), que segue as regras
     * da meta de adulto (caminho em curva de % semanal, situacao, tendencia). null se nao for o caso.
     */
    public static function kgGoal(array $goal): ?array
    {
        if ($goal['kind'] !== WeightGoalKind::IMC_Z || ($goal['target_weight_kg'] ?? null) === null || ($goal['start_weight_kg'] ?? null) === null) {
            return null;
        }
        return ['kind' => WeightGoalKind::PESO, 'start_value' => $goal['start_weight_kg'], 'target_value' => $goal['target_weight_kg']] + $goal;
    }

    /** @return array{0:list<array>,1:array,2:list<array>} pontos (desde a partida), situacao e pontos de antes da partida */
    public static function evaluate(array $goal, array $patient, string $today, ?string $untilYmd = null, ?array $measurements = null): array
    {
        $measurements ??= Container::measurements()->current((int) $patient['id']);
        $points = WeightGoalPoints::build((string) $goal['kind'], $patient, $measurements, (string) $goal['start_on']);
        if ($untilYmd !== null) {
            $points = array_values(array_filter($points, static fn (array $p): bool => $p['on'] <= $untilYmd));
        }
        $prior = WeightGoalPoints::prior((string) $goal['kind'], $patient, $measurements, (string) $goal['start_on']);
        return [$points, WeightGoalProgress::compute($goal, $points, $untilYmd ?? $today, $prior), $prior];
    }

    private function render(Request $r, array $patient, array $errors, array $values): Response
    {
        $user = $r->attributes['user'];
        $id = (int) $patient['id'];
        $today = date('Y-m-d');
        $allowed = WeightGoalKind::allowed((string) $patient['birth_date'], $today);
        $current = Container::measurements()->current($id);
        $starts = [];
        foreach ($allowed as $k) {
            $starts[$k] = WeightGoalPoints::starting($k, $patient, $current);
        }
        $weightNow = WeightGoalPoints::starting(WeightGoalKind::PESO, $patient, $current);
        $lastHeight = null;
        foreach (array_reverse($current) as $m) {
            if ($m['height_cm'] !== null && $m['superseded_at'] === null && $m['deleted_at'] === null) {
                $lastHeight = ['cm' => (float) $m['height_cm'], 'on' => substr((string) $m['measured_on'], 0, 10)];
                break;
            }
        }
        $history = [];
        foreach (Container::weightGoals()->history($id) as $g) {
            if ($g['ended_at'] === null) {
                continue;
            }
            $until = substr((string) $g['ended_at'], 0, 10);
            $history[] = ['goal' => $g, 'progress' => self::evaluate($g, $patient, $today, $until, $current)[1]];
        }
        return Response::html(View::render('WeightGoals/views/index.php', [
            'patient' => $patient, 'errors' => $errors, 'values' => $values,
            'card' => self::card($user, $id, $today, $current), 'allowed' => $allowed, 'starts' => $starts,
            'zLimit' => in_array(WeightGoalKind::IMC_Z, $allowed, true) ? WeightGoalKind::zDeadlineLimit((string) $patient['birth_date']) : null,
            'history' => $history, 'weightNow' => $weightNow, 'lastHeight' => $lastHeight,
            'needToday' => self::needsTodayWeight($patient, $current, $today), 'today' => $today,
            'title' => 'Meta de peso', 'userName' => $user['name'], 'active' => '/pacientes',
        ], 'Layout/views/layout.php'));
    }

    private function num(string $raw): ?float
    {
        try {
            return Num::parse($raw);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function patient(int $id): array
    {
        $p = Container::patients()->find($id);
        if ($p === null) {
            throw new HttpException(404);
        }
        return $p;
    }
}
