<?php
declare(strict_types=1);

namespace Tests\Http;

use App\Core\App;
use App\Core\Container;
use App\Core\Csrf;
use App\Core\Request;
use App\Core\Response;
use Tests\DbTestCase;

final class WeightGoalPagesTest extends DbTestCase
{
    private array $medico;

    protected function setUp(): void
    {
        parent::setUp();
        $this->medico = $this->makeUser('medico', ['is_admin' => 1]);
    }

    private function get(string $path): Response
    {
        return App::create()->handle(new Request('GET', $path));
    }

    private function post(string $path, array $data = []): Response
    {
        $data['_csrf'] = Csrf::token();
        return App::create()->handle(new Request('POST', $path, [], $data, [], ['REMOTE_ADDR' => '127.0.0.1']));
    }

    private function loginAs(array $u): void
    {
        $this->db->run('UPDATE users SET totp_enabled = 1 WHERE id = ?', [$u['id']]);
        Container::auth()->completeLogin((int) $u['id'], new Request('POST', '/login'));
    }

    private function patient(string $birth, string $sex = 'F'): array
    {
        return $this->makePatient(['birth_date' => $birth, 'sex' => $sex, 'created_by' => $this->medico['id'], 'responsible_professional_id' => $this->medico['id']]);
    }

    private function measure(array $p, string $on, float $kg, ?float $cm = 170.0): void
    {
        Container::measurements()->create((int) $p['id'], ['measured_on' => $on, 'weight_kg' => $kg, 'height_cm' => $cm, 'position' => $cm === null ? null : 'em_pe'], 'equipe', (int) $this->medico['id']);
    }

    /** Meta ativa gravada direto (partida no passado, o que a tela nao permite mais sem a pesagem de hoje). */
    private function goalAt(array $p, string $startOn, float $start, float $target, string $deadline): void
    {
        $this->db->insert('weight_goals', ['patient_id' => $p['id'], 'kind' => 'peso', 'start_on' => $startOn, 'start_value' => $start,
            'target_value' => $target, 'target_date' => $deadline, 'created_by' => $this->medico['id']]);
    }

    private function future(string $mod): string
    {
        return (new \DateTimeImmutable('today'))->modify($mod)->format('Y-m-d');
    }

    private function url(array $p, string $suffix = ''): string
    {
        return '/pacientes/' . $p['id'] . '/meta-peso' . $suffix;
    }

    public function test_doctor_sets_adult_goal(): void
    {
        $p = $this->patient('1990-04-02');
        $this->measure($p, date('Y-m-d'), 92.0);
        $this->loginAs($this->medico);
        $page = $this->get($this->url($p));
        $this->assertSame(200, $page->status);
        $this->assertStringNotContainsString('name="tipo"', $page->body); // adulto: so kg
        $res = $this->post($this->url($p), ['alvo' => '82,5', 'prazo' => $this->future('+6 months'), 'notas' => '']);
        $this->assertSame(302, $res->status);
        $g = Container::weightGoals()->active((int) $p['id']);
        $this->assertSame('peso', $g['kind']);
        $this->assertSame(92.0, (float) $g['start_value']);
        $body = $this->get($this->url($p))->body;
        $this->assertStringContainsString('82,5', $body);
        $this->assertStringContainsString('Aguardando a primeira medição', $body);
        $views = (int) $this->db->one("SELECT COUNT(*) n FROM audit_log WHERE action = 'view' AND patient_id = ? AND after_json LIKE '%meta_peso%'", [$p['id']])['n'];
        $this->assertSame(2, $views); // as duas aberturas da pagina
    }

    public function test_kind_choice_by_age(): void
    {
        $teen = $this->patient('2011-02-01');
        $this->measure($teen, date('Y-m-d'), 70.0, 165.0);
        $kid = $this->patient('2016-05-10');
        $this->measure($kid, date('Y-m-d'), 40.0, 140.0);
        $this->loginAs($this->medico);
        $this->assertStringContainsString('name="tipo"', $this->get($this->url($teen))->body);
        $this->assertStringNotContainsString('name="tipo"', $this->get($this->url($kid))->body);
        $res = $this->post($this->url($kid), ['tipo' => 'peso', 'alvo' => '36', 'prazo' => $this->future('+6 months')]);
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('não está disponível', $res->body);
        $this->assertNull(Container::weightGoals()->active((int) $kid['id']));
        $this->assertSame(302, $this->post($this->url($kid), ['tipo' => 'imc_z', 'alvo' => '1,0', 'peso_alvo' => '37', 'prazo' => $this->future('+6 months')])->status);
        $this->assertStringContainsString('com a altura atual', $this->get($this->url($kid))->body);
    }

    public function test_replace_and_end(): void
    {
        $p = $this->patient('1990-04-02');
        $this->measure($p, date('Y-m-d'), 92.0);
        $this->loginAs($this->medico);
        $this->post($this->url($p), ['alvo' => '85', 'prazo' => $this->future('+6 months')]);
        $this->post($this->url($p), ['alvo' => '80', 'prazo' => $this->future('+8 months')]);
        $this->assertStringContainsString('substituída', $this->get($this->url($p))->body);
        $g = Container::weightGoals()->active((int) $p['id']);
        $this->assertSame(302, $this->post($this->url($p, '/encerrar'), ['meta' => (string) $g['id']])->status);
        $this->assertNull(Container::weightGoals()->active((int) $p['id']));
        $this->assertStringContainsString('Nenhuma meta de peso', $this->get('/pacientes/' . $p['id'])->body);
    }

    public function test_goal_change_keeps_previous_measurements(): void
    {
        $p = $this->patient('1990-04-02');
        $this->measure($p, $this->future('-60 days'), 104.0);
        $this->goalAt($p, $this->future('-60 days'), 104.0, 90.0, $this->future('+6 months'));
        foreach ([-45, -30, -15] as $i => $d) {
            $this->measure($p, $this->future($d . ' days'), 103.0 - $i);
        }
        $this->measure($p, $this->future('-300 days'), 110.0); // mais de 6 meses antes: fica de fora
        $this->loginAs($this->medico);
        $this->assertSame(302, $this->post($this->url($p), ['peso_hoje' => '100', 'alvo' => '85', 'prazo' => $this->future('+8 months')])->status);
        $j = json_decode($this->get($this->url($p, '.json'))->body, true);
        $this->assertCount(1, $j['points']);
        $this->assertSame([$this->future('-60 days'), $this->future('-45 days'), $this->future('-30 days'), $this->future('-15 days')], array_column($j['prior'], 0));
        $this->assertCount(2, $j['trend']);
        $this->assertSame($this->future('-60 days'), $j['trend'][0][0]);
        $page = $this->get($this->url($p))->body;
        $this->assertStringContainsString('antes da meta', $page);
        $this->assertStringContainsString('id="calc-meta"', $page);
        $this->assertStringContainsString('name="calc_atual" value="100,0"', $page);
        $this->assertStringNotContainsString('name="peso_hoje"', $page); // ja pesou hoje
        $this->assertStringContainsString('weight-goal-calc.js', $page);
    }

    public function test_old_weight_asks_today_weight_and_uses_it_as_start(): void
    {
        $p = $this->patient('1990-04-02');
        $this->measure($p, $this->future('-3 days'), 92.0);
        $this->loginAs($this->medico);
        $page = $this->get($this->url($p))->body;
        $this->assertStringContainsString('name="peso_hoje"', $page);
        $this->assertStringContainsString('A última pesagem é de ' . fmt_date($this->future('-3 days')) . ' (92,0 kg)', $page);
        $this->assertStringNotContainsString('name="altura_hoje"', $page); // adulto: so kg
        $this->assertStringContainsString('data-start="' . date('Y-m-d') . '"', $page);

        $res = $this->post($this->url($p), ['alvo' => '85', 'prazo' => $this->future('+6 months')]);
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('Informe o peso de hoje', $res->body);

        // meta invalida: o peso de hoje tambem nao e gravado
        $res = $this->post($this->url($p), ['peso_hoje' => '91,4', 'alvo' => '', 'prazo' => $this->future('+6 months')]);
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('value="91,4"', $res->body);
        $todays = fn (): int => (int) $this->db->one('SELECT COUNT(*) n FROM measurements WHERE patient_id = ? AND measured_on = ?', [$p['id'], date('Y-m-d')])['n'];
        $this->assertSame(0, $todays());

        $this->assertSame(302, $this->post($this->url($p), ['peso_hoje' => '91,4', 'alvo' => '85', 'prazo' => $this->future('+6 months')])->status);
        $this->assertSame(1, $todays());
        $g = Container::weightGoals()->active((int) $p['id']);
        $this->assertSame([date('Y-m-d'), 91.4], [(string) $g['start_on'], (float) $g['start_value']]);
        $this->assertStringNotContainsString('name="peso_hoje"', $this->get($this->url($p))->body);
    }

    public function test_child_z_goal_asks_today_height(): void
    {
        $kid = $this->patient('2016-05-10');
        $this->measure($kid, $this->future('-10 days'), 40.0, 140.0);
        $this->loginAs($this->medico);
        $page = $this->get($this->url($kid))->body;
        $this->assertStringContainsString('name="altura_hoje"', $page);
        $this->assertStringContainsString('última: 140,0 cm', $page);
        $res = $this->post($this->url($kid), ['peso_hoje' => '39,8', 'alvo' => '1,0', 'prazo' => $this->future('+6 months')]);
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('Informe também a altura de hoje', $res->body);
        $this->assertSame(302, $this->post($this->url($kid), ['peso_hoje' => '39,8', 'altura_hoje' => '140,5', 'alvo' => '1,0', 'peso_alvo' => '37', 'prazo' => $this->future('+6 months')])->status);
        $g = Container::weightGoals()->active((int) $kid['id']);
        $this->assertSame(date('Y-m-d'), (string) $g['start_on']);
        $m = $this->db->one('SELECT weight_kg, height_cm, position, source FROM measurements WHERE patient_id = ? AND measured_on = ?', [$kid['id'], date('Y-m-d')]);
        $this->assertSame([39.8, 140.5, 'em_pe', 'equipe'], [(float) $m['weight_kg'], (float) $m['height_cm'], $m['position'], $m['source']]);
    }

    public function test_child_z_goal_has_extra_weight_chart_with_adult_rules(): void
    {
        $kid = $this->patient('2016-05-10');
        $this->measure($kid, date('Y-m-d'), 40.0, 140.0);
        $this->loginAs($this->medico);
        $page = $this->get($this->url($kid))->body;
        $this->assertStringContainsString('name="peso_alvo"', $page);
        $res = $this->post($this->url($kid), ['alvo' => '1,0', 'prazo' => $this->future('+6 months')]);
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('Informe o peso alvo (kg)', $res->body);
        $this->assertSame(302, $this->post($this->url($kid), ['alvo' => '1,0', 'peso_alvo' => '36,5', 'prazo' => $this->future('+6 months')])->status);

        $z = json_decode($this->get($this->url($kid, '.json'))->body, true);
        $this->assertSame(['imc_z', 'z', 2], [$z['kind'], $z['unit'], count($z['path'])]); // escore-z como esta: reta
        $kg = json_decode(App::create()->handle(new Request('GET', $this->url($kid, '.json'), ['escala' => 'kg']))->body, true);
        $this->assertSame(['peso', 'kg', 36.5], [$kg['kind'], $kg['unit'], $kg['target']]);
        $this->assertSame([date('Y-m-d'), 40.0], [$kg['path'][0][0], (float) $kg['path'][0][1]]);
        $this->assertGreaterThan(2, count($kg['path'])); // curva semanal, como no adulto
        $this->assertEqualsWithDelta(1 - (36.5 / 40) ** (7 / \App\Growth\Age::days(date('Y-m-d'), $this->future('+6 months'))), $kg['weeklyRate'], 1e-9);

        $page = $this->get($this->url($kid))->body;
        $this->assertStringContainsString('id="weight-goal-chart-kg"', $page);
        $this->assertStringContainsString('meta-peso.json?escala=kg', $page);
        $this->assertStringContainsString('Peso: alvo 36,5 kg', $page);

        // meta em kg (adulto): sem o segundo grafico; ?escala=kg nao tem dados
        $p = $this->patient('1990-04-02');
        $this->measure($p, date('Y-m-d'), 92.0);
        $this->post($this->url($p), ['alvo' => '85', 'prazo' => $this->future('+6 months')]);
        $this->assertStringNotContainsString('weight-goal-chart-kg', $this->get($this->url($p))->body);
        $this->assertSame(['goal' => null], json_decode(App::create()->handle(new Request('GET', $this->url($p, '.json'), ['escala' => 'kg']))->body, true));
    }

    public function test_without_measurement_asks_today_weight(): void
    {
        $p = $this->patient('1990-04-02');
        $this->loginAs($this->medico);
        $body = $this->get($this->url($p))->body;
        $this->assertStringContainsString('Ainda não há pesagem.', $body);
        $this->assertStringContainsString('name="peso_hoje"', $body);
        $this->assertSame(302, $this->post($this->url($p), ['peso_hoje' => '92', 'alvo' => '85', 'prazo' => $this->future('+6 months')])->status);
        $this->assertSame(92.0, (float) Container::weightGoals()->active((int) $p['id'])['start_value']);
    }

    public function test_json_points_path_and_trend(): void
    {
        $p = $this->patient('1990-04-02');
        $this->measure($p, $this->future('-50 days'), 100.0);
        $this->goalAt($p, $this->future('-50 days'), 100.0, 90.0, $this->future('+50 days'));
        $this->loginAs($this->medico);
        foreach ([-40, -30, -20] as $d) {
            $this->measure($p, $this->future($d . ' days'), 100 + $d / 20);
        }
        $j = json_decode($this->get($this->url($p, '.json'))->body, true);
        $this->assertSame('kg', $j['unit']);
        $this->assertCount(4, $j['points']);
        $this->assertSame([$this->future('-50 days'), 100], [$j['path'][0][0], (int) $j['path'][0][1]]);
        $this->assertSame([$this->future('+50 days'), 90], [$j['path'][count($j['path']) - 1][0], (int) $j['path'][count($j['path']) - 1][1]]);
        $this->assertCount(16, $j['path']); // curva semanal: partida, 14 semanas, prazo
        $this->assertEqualsWithDelta(1 - 0.9 ** 0.07, $j['weeklyRate'], 1e-9);
        $this->assertNull($j['trend']);
        $page = $this->get($this->url($p))->body;
        $this->assertStringContainsString('esperado em ' . fmt_date($this->future('-20 days')) . ' no caminho', $page);
        $this->assertStringNotContainsString('esperado hoje', $page);
        $this->measure($p, $this->future('-10 days'), 99.0);
        $j = json_decode($this->get($this->url($p, '.json'))->body, true);
        $this->assertCount(2, $j['trend']);
        $this->assertSame($this->future('+50 days'), $j['trend'][1][0]);
    }

    public function test_access(): void
    {
        $p = $this->patient('1990-04-02');
        $this->measure($p, date('Y-m-d'), 92.0);
        $nutri = $this->makeUser('nutricionista');
        $this->db->insert('professional_access', ['patient_id' => $p['id'], 'professional_id' => $nutri['id'], 'granted_by' => $this->medico['id']]);
        $this->loginAs($nutri);
        $this->assertSame(200, $this->get($this->url($p))->status);
        $this->assertSame(302, $this->post($this->url($p), ['alvo' => '85', 'prazo' => $this->future('+6 months')])->status);
        $this->assertStringContainsString('cartao-meta-peso', $this->get('/pacientes/' . $p['id'])->body);

        $other = $this->makeUser('nutricionista');
        $this->loginAs($other);
        $this->assertSame(403, $this->get($this->url($p))->status);
        $this->assertSame(403, $this->get($this->url($p, '.json'))->status);
        $this->assertSame(403, $this->post($this->url($p), ['alvo' => '80', 'prazo' => $this->future('+6 months')])->status);

        $sec = $this->makeUser('secretaria');
        $this->loginAs($sec);
        $this->assertSame(403, $this->get($this->url($p))->status);
        $this->assertStringNotContainsString('cartao-meta-peso', $this->get('/pacientes/' . $p['id'])->body);
    }

    public function test_family_never_sees_goal(): void
    {
        $kid = $this->patient('2016-05-10');
        $this->measure($kid, date('Y-m-d'), 40.0, 140.0);
        $this->loginAs($this->medico);
        $this->post($this->url($kid), ['tipo' => 'imc_z', 'alvo' => '1,0', 'peso_alvo' => '37', 'prazo' => $this->future('+6 months')]);
        $g = $this->makeUser('responsavel');
        $this->db->insert('guardian_links', ['patient_id' => $kid['id'], 'user_id' => $g['id'], 'relationship' => 'mãe', 'created_by' => $this->medico['id']]);
        $this->loginAs($g);
        $this->assertSame(403, $this->get($this->url($kid))->status);
        $this->assertSame(403, $this->get($this->url($kid, '.json'))->status);
        foreach (['', '/crescimento'] as $s) {
            $res = $this->get('/portal/p/' . $kid['id'] . $s);
            $this->assertSame(200, $res->status, $s);
            $this->assertStringNotContainsString('Meta de peso', $res->body, $s);
        }
    }

    public function test_equivalent_kg_uses_age_and_corrected_height_of_last_measurement(): void
    {
        $kid = $this->patient('2022-01-15');
        Container::measurements()->create((int) $kid['id'], ['measured_on' => '2025-11-10', 'weight_kg' => 16.0, 'height_cm' => 100.0, 'position' => 'deitado'], 'equipe', (int) $this->medico['id']);
        $this->db->insert('weight_goals', ['patient_id' => $kid['id'], 'kind' => 'imc_z', 'start_on' => '2025-11-10', 'start_value' => 0.9, 'target_value' => 0.5,
            'target_date' => $this->future('+6 months'), 'created_by' => $this->medico['id']]);
        $card = \App\WeightGoals\WeightGoalController::card($this->medico, (int) $kid['id'], date('Y-m-d'));
        $bmi = Container::growth()->bmiForZ('F', '2022-01-15', '2025-11-10', 0.5);
        $this->assertEqualsWithDelta($bmi * 0.993 ** 2, $card['equivalentKg'], 1e-9);
    }

    public function test_page_query_count_does_not_grow_with_old_goals(): void
    {
        $p = $this->patient('1990-04-02');
        $this->measure($p, date('Y-m-d'), 92.0);
        $this->loginAs($this->medico);
        $old = function (int $n) use ($p): void {
            for ($i = 0; $i < $n; $i++) {
                $this->db->insert('weight_goals', ['patient_id' => $p['id'], 'kind' => 'peso', 'start_on' => $this->future('-3 days'), 'start_value' => 92, 'target_value' => 85,
                    'target_date' => $this->future('+6 months'), 'created_by' => $this->medico['id'], 'ended_at' => date('Y-m-d H:i:s'), 'ended_by' => $this->medico['id'], 'end_reason' => 'encerrada']);
            }
        };
        $count = function () use ($p): int {
            $before = (int) $this->db->one("SHOW SESSION STATUS LIKE 'Questions'")['Value'];
            $this->assertSame(200, $this->get($this->url($p))->status);
            return (int) $this->db->one("SHOW SESSION STATUS LIKE 'Questions'")['Value'] - $before;
        };
        $old(1);
        $small = $count();
        $old(4);
        $this->assertSame($small, $count());
    }

    public function test_revoked_release_closes_goal_and_timeline(): void
    {
        $p = $this->patient('1990-04-02');
        $this->measure($p, date('Y-m-d'), 92.0);
        $nutri = $this->makeUser('nutricionista');
        $this->db->insert('professional_access', ['patient_id' => $p['id'], 'professional_id' => $nutri['id'], 'granted_by' => $this->medico['id']]);
        $this->loginAs($nutri);
        $this->assertSame(200, $this->get($this->url($p))->status);
        $this->db->run('UPDATE professional_access SET revoked_at = NOW() WHERE patient_id = ? AND professional_id = ?', [$p['id'], $nutri['id']]);
        $this->assertSame(403, $this->get($this->url($p))->status);
        $this->assertSame(403, $this->get($this->url($p, '.json'))->status);
        $this->assertSame(403, $this->post($this->url($p), ['alvo' => '85', 'prazo' => $this->future('+6 months')])->status);
        $this->assertSame(403, $this->get('/pacientes/' . $p['id'] . '/linha-do-tempo')->status);
    }
}
