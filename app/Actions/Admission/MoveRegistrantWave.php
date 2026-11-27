<?php

namespace App\Actions\Admission;

use App\Actions\Billing\IssueBill;
use App\Actions\Notes\WritePersonAuditNote;
use App\Enums\BillType;
use App\Enums\RegistrantStatus;
use App\Models\ExamDay;
use App\Models\PaymentAllocation;
use App\Models\Registrant;
use App\Models\User;
use App\Models\Wave;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MoveRegistrantWave
{
    public function __construct(
        private ResolveRuleset $resolveRuleset,
        private IssueBill $issueBill,
        private WritePersonAuditNote $writeAuditNote,
    ) {}

    /**
     * The parent picked the wrong wave (and so the wrong year): move the registration to the right one. The ruleset
     * is looked up again for the new wave. When it is another ruleset, the frozen copy on the registration is
     * replaced and the bills are issued again from it, which is only allowed while nothing has been paid against
     * them. A chosen exam session that is not offered for the new wave is released, and scores already entered stay
     * only when the exam aspects are the same. The status and the uploaded files stay as they are. A private note
     * on the child records the move and the reason.
     *
     * @throws ValidationException
     */
    public function handle(Registrant $registrant, Wave $wave, User $by, string $reason): void
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Tulis alasan memindahkan gelombang.']);
        }

        DB::transaction(function () use ($registrant, $wave, $by, $reason): void {
            $fresh = Registrant::query()->lockForUpdate()->with(['person', 'wave', 'organization'])->findOrFail($registrant->getKey());

            $this->guard($fresh, $wave);

            $ruleset = $this->resolveRuleset->handle($wave->id, $fresh->organization_id, $fresh->person->gender);

            if ($ruleset === null) {
                throw ValidationException::withMessages(['wave_id' => "Belum ada aturan pendaftaran yang berlaku untuk gelombang {$wave->name}. Atur dulu aturannya."]);
            }

            $previousWave = $fresh->wave;
            $previousRulesetName = $fresh->ruleset_snapshot['name'] ?? '-';
            $rulesetChanged = $fresh->ruleset_id !== $ruleset->id;
            $snapshot = $rulesetChanged ? $ruleset->toSnapshot() : null;
            $changes = [];

            if ($snapshot !== null) {
                $this->guardRulesetChange($fresh, $snapshot);
            }

            $fresh->wave_id = $wave->id;

            if ($snapshot !== null) {
                $aspectsChanged = $this->aspects($fresh->ruleset_snapshot) !== $this->aspects($snapshot);
                $oldTypes = $fresh->bills()->pluck('type')->map(fn (BillType $type): string => $type->value)->all();

                $fresh->ruleset_id = $ruleset->id;
                $fresh->ruleset_snapshot = $snapshot;

                if ($aspectsChanged) {
                    $fresh->exam_scores = null;
                }

                $fresh->save();
                $this->reissueBills($fresh, $oldTypes);
                $changes[] = "aturan diganti dari \"{$previousRulesetName}\" ke \"{$ruleset->name}\" dan tagihan diterbitkan ulang";
            } else {
                $fresh->save();
            }

            if ($fresh->exam_session_id !== null && ! ExamDay::query()->forRegistrant($fresh)->whereHas('sessions', fn ($sessions) => $sessions->whereKey($fresh->exam_session_id))->exists()) {
                $fresh->update(['exam_session_id' => null]);
                $changes[] = 'sesi ujian dilepas karena tidak ditawarkan untuk gelombang baru';
            }

            $this->writeAuditNote->handle(
                $fresh->person,
                $by,
                "Pendaftaran di {$fresh->organization?->name} dipindah oleh {$by->name} dari gelombang {$previousWave->name} ke {$wave->name}. Alasan: {$reason}"
                    .($changes === [] ? '' : ' Dampaknya: '.implode('; ', $changes).'.'),
            );

            $registrant->setRawAttributes($fresh->getAttributes(), sync: true);
            $registrant->unsetRelation('wave');
        });
    }

    /**
     * @throws ValidationException
     */
    private function guard(Registrant $registrant, Wave $wave): void
    {
        if ($registrant->status === RegistrantStatus::Placed || $registrant->student()->exists()) {
            throw ValidationException::withMessages(['wave_id' => 'Sudah ditempatkan sebagai siswa. Batalkan penempatannya dulu.']);
        }

        if ($registrant->wave_id === $wave->id) {
            throw ValidationException::withMessages(['wave_id' => 'Pendaftar ini sudah berada di gelombang itu.']);
        }

        $duplicate = Registrant::query()
            ->where('person_id', $registrant->person_id)
            ->where('organization_id', $registrant->organization_id)
            ->where('wave_id', $wave->id)
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages(['wave_id' => "Anak ini sudah punya pendaftaran lain di gelombang {$wave->name}. Hapus salah satunya dulu."]);
        }
    }

    /**
     * The bills follow the ruleset, so they can only be replaced while no money has been recorded against them, and
     * scores that were entered cannot be kept when the new ruleset grades other aspects.
     *
     * @param  array<string, mixed>  $snapshot
     *
     * @throws ValidationException
     */
    private function guardRulesetChange(Registrant $registrant, array $snapshot): void
    {
        $hasPayments = PaymentAllocation::query()
            ->whereIn('bill_item_id', DB::table('bill_items')
                ->join('bills', 'bills.id', '=', 'bill_items.bill_id')
                ->where('bills.registrant_id', $registrant->id)
                ->select('bill_items.id'))
            ->exists();

        if ($hasPayments) {
            throw ValidationException::withMessages(['wave_id' => 'Gelombang itu memakai aturan lain, sedangkan sudah ada pembayaran yang tercatat pada tagihan lama. Batalkan pembayarannya dulu, lalu pindahkan.']);
        }

        $hasScores = collect($registrant->exam_scores ?? [])->contains(fn ($score): bool => $score !== null);

        if ($hasScores && $this->aspects($registrant->ruleset_snapshot) !== $this->aspects($snapshot)) {
            throw ValidationException::withMessages(['wave_id' => 'Nilai ujian sudah diisi, dan aturan di gelombang itu menilai aspek yang berbeda. Kosongkan nilainya dulu.']);
        }
    }

    /**
     * @param  list<string>  $oldTypes
     */
    private function reissueBills(Registrant $registrant, array $oldTypes): void
    {
        $registrant->bills()->delete();

        $types = collect([BillType::Registration->value, ...$oldTypes]);

        if (in_array($registrant->status, [RegistrantStatus::Validated, RegistrantStatus::Announced], true)) {
            $types->push(BillType::Settlement->value);
        }

        foreach ($types->unique() as $type) {
            $this->issueBill->handle($registrant, BillType::from($type));
        }
    }

    /**
     * @param  array<string, mixed>|null  $snapshot
     * @return list<array{name: mixed, scale: mixed}>
     */
    private function aspects(?array $snapshot): array
    {
        return array_map(fn (array $aspect): array => ['name' => $aspect['name'], 'scale' => $aspect['scale'] ?? null], $snapshot['exam_aspects'] ?? []);
    }
}
