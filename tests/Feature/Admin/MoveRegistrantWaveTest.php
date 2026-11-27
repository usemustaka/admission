<?php

use App\Enums\Ability;
use App\Enums\BillType;
use App\Enums\DefaultRole;
use App\Enums\RegistrantStatus;
use App\Models\Bill;
use App\Models\ExamDay;
use App\Models\ExamSession;
use App\Models\Note;
use App\Models\Registrant;
use App\Models\Ruleset;
use App\Models\RulesetBill;
use App\Models\RulesetBillItem;
use App\Models\Student;
use App\Models\Wave;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->admin = userWithRole(DefaultRole::Admin);
    $this->oldWave = Wave::factory()->create(['name' => 'Gelombang 1 2028/2029']);
    $this->newWave = Wave::factory()->create(['name' => 'Gelombang 1 2027/2028']);
    $this->registrant = admissionRegistrant(RegistrantStatus::Review, ['wave_id' => $this->oldWave->id]);
});

/**
 * A ruleset only for the wave, which outranks the general one, with a registration bill of one item.
 */
function waveRuleset(Wave $wave, int $amount = 250000, ?array $aspects = null): Ruleset
{
    $ruleset = Ruleset::factory()->create(['wave_id' => $wave->id, 'priority' => 0]);
    $bill = RulesetBill::factory()->create(['ruleset_id' => $ruleset->id, 'type' => BillType::Registration]);
    RulesetBillItem::factory()->create(['ruleset_bill_id' => $bill->id, 'name' => 'Biaya formulir', 'amount' => $amount]);

    foreach ($aspects ?? [] as $name) {
        $ruleset->examAspects()->create(['name' => $name, 'passing_score' => 70]);
    }

    return $ruleset;
}

function moveTo(Wave $wave, Registrant $registrant, string $reason = 'Salah pilih gelombang'): TestResponse
{
    return test()->post(route('admin.registrants.move-wave', $registrant), ['wave_id' => $wave->id, 'reason' => $reason]);
}

test('moving to a wave with another ruleset swaps the copy, issues the bills again and leaves a private note', function () {
    $ruleset = waveRuleset($this->newWave, aspects: ['Tes tulis', 'Wawancara']);
    $oldBill = Bill::factory()->create(['registrant_id' => $this->registrant->id, 'type' => BillType::Registration]);

    $this->actingAs($this->admin);
    moveTo($this->newWave, $this->registrant)->assertSessionHasNoErrors();

    $fresh = $this->registrant->fresh();
    $bill = $fresh->bills()->with('items')->sole();

    expect($fresh->wave_id)->toBe($this->newWave->id)
        ->and($fresh->ruleset_id)->toBe($ruleset->id)
        ->and($fresh->ruleset_snapshot['name'])->toBe($ruleset->name)
        ->and($fresh->status)->toBe(RegistrantStatus::Review)
        ->and(Bill::find($oldBill->id))->toBeNull()
        ->and($bill->items->pluck('amount')->all())->toBe([250000])
        ->and(Note::where('person_id', $fresh->person_id)->where('body', 'like', '%Gelombang 1 2028/2029%Gelombang 1 2027/2028%Salah pilih gelombang%')->exists())->toBeTrue();
});

test('the chosen exam session is released when the new wave does not offer it, and kept when it does', function () {
    waveRuleset($this->newWave);
    $session = examSessionFor($this->registrant);
    $this->registrant->update(['exam_session_id' => $session->id]);

    $this->actingAs($this->admin);
    moveTo($this->newWave, $this->registrant)->assertSessionHasNoErrors();

    expect($this->registrant->fresh()->exam_session_id)->toBeNull()
        ->and(ExamSession::find($session->id))->not->toBeNull();

    $kept = admissionRegistrant(RegistrantStatus::Review, ['wave_id' => $this->oldWave->id]);
    $shared = ExamSession::factory()->create(['exam_day_id' => ExamDay::factory()->create(['organization_id' => null, 'wave_id' => null])->id]);
    $kept->update(['exam_session_id' => $shared->id]);

    moveTo($this->newWave, $kept)->assertSessionHasNoErrors();

    expect($kept->fresh()->exam_session_id)->toBe($shared->id);
});

test('a registration with a payment on its bills cannot change ruleset, and nothing changes', function () {
    waveRuleset($this->newWave);
    [$paid, $bill] = billedChild(userWithRole(DefaultRole::User));
    $paid->update(['wave_id' => $this->oldWave->id]);
    verifiedPayment($bill->items->first(), 50000);

    $this->actingAs($this->admin);
    moveTo($this->newWave, $paid)->assertSessionHasErrors('wave_id');

    expect($paid->fresh()->wave_id)->toBe($this->oldWave->id)
        ->and(Bill::find($bill->id))->not->toBeNull();
});

test('entered scores block a move to a ruleset that grades other aspects, but not an empty one', function () {
    waveRuleset($this->newWave, aspects: ['Hafalan']);
    $this->registrant->update(['exam_scores' => [80, 70]]);

    $this->actingAs($this->admin);
    moveTo($this->newWave, $this->registrant)->assertSessionHasErrors('wave_id');

    expect($this->registrant->fresh()->wave_id)->toBe($this->oldWave->id)
        ->and($this->registrant->fresh()->exam_scores)->toBe([80, 70]);

    $this->registrant->update(['exam_scores' => [null, null]]);
    moveTo($this->newWave, $this->registrant)->assertSessionHasNoErrors();

    expect($this->registrant->fresh()->wave_id)->toBe($this->newWave->id)
        ->and($this->registrant->fresh()->exam_scores)->toBeNull();
});

test('a wave without an applicable ruleset, the same wave, a duplicate and a placed registrant are refused', function () {
    $this->actingAs($this->admin);

    $unreachable = Wave::factory()->create();
    Ruleset::query()->update(['is_active' => false]);
    moveTo($unreachable, $this->registrant)->assertSessionHasErrors('wave_id');
    Ruleset::query()->update(['is_active' => true]);

    moveTo($this->oldWave, $this->registrant)->assertSessionHasErrors('wave_id');

    Registrant::factory()->create(['person_id' => $this->registrant->person_id, 'organization_id' => $this->registrant->organization_id, 'wave_id' => $this->newWave->id]);
    moveTo($this->newWave, $this->registrant)->assertSessionHasErrors('wave_id');

    $placed = admissionRegistrant(RegistrantStatus::Placed, ['wave_id' => $this->oldWave->id]);
    Student::factory()->create(['registrant_id' => $placed->id]);
    moveTo(Wave::factory()->create(), $placed)->assertForbidden();

    expect($this->registrant->fresh()->wave_id)->toBe($this->oldWave->id);
});

test('a reason is required', function () {
    waveRuleset($this->newWave);

    $this->actingAs($this->admin)->post(route('admin.registrants.move-wave', $this->registrant), ['wave_id' => $this->newWave->id])->assertSessionHasErrors('reason');

    expect($this->registrant->fresh()->wave_id)->toBe($this->oldWave->id);
});

test('only staff who may manage registrants and hold the move ability can move them, and the page offers it to them', function () {
    waveRuleset($this->newWave);

    $this->actingAs(userWithRole(DefaultRole::Operator));
    moveTo($this->newWave, $this->registrant)->assertForbidden();
    $this->get(route('admin.registrants.show', $this->registrant))->assertInertia(fn ($page) => $page->where('can.move_wave', false)->where('waves', []));

    auth()->user()->givePermissionTo(Ability::RegistrantMoveWave->value);
    $this->get(route('admin.registrants.show', $this->registrant))->assertInertia(fn ($page) => $page->where('can.move_wave', true)->has('waves', 1));

    moveTo($this->newWave, $this->registrant)->assertSessionHasNoErrors();

    expect($this->registrant->fresh()->wave_id)->toBe($this->newWave->id);
});
