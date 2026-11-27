<?php

namespace App\Http\Controllers\Admin\Admission;

use App\Actions\Admission\DeleteRegistrant;
use App\Enums\Ability;
use App\Http\Controllers\Controller;
use App\Models\Registrant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Throwable;

class RegistrantDeleteController extends Controller
{
    /** Registrants one bulk delete handles; each one is checked on its own. */
    public const MAX_IDS = 100;

    /** What staff type to confirm deleting several registrants at once. */
    public const BULK_CONFIRMATION = 'HAPUS';

    public function destroy(Request $request, Registrant $registrant, DeleteRegistrant $deleteRegistrant): RedirectResponse
    {
        Gate::authorize('delete', $registrant);

        $validated = $this->validated($request);
        $this->confirm($validated['confirmation'], [$registrant->person->name, $registrant->submitted_name]);

        $result = $deleteRegistrant->handle($registrant, $request->user(), $validated['reason'], (bool) ($validated['delete_account'] ?? false));

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$result['name']} sudah dihapus".($result['account_deleted'] ? ' beserta akun orang tuanya.' : '.')]);

        return to_route('admin.registrants.index');
    }

    /**
     * Delete the ticked registrants one by one. Each is checked on its own (placed ones and ones with payments are
     * skipped), so one that does not qualify never blocks the others.
     */
    public function bulk(Request $request, DeleteRegistrant $deleteRegistrant): RedirectResponse
    {
        abort_unless($request->user()->can(Ability::RegistrantDelete->value) && $request->user()->can('viewAny', Registrant::class), 403);

        $validated = $this->validated($request, withIds: true);
        $this->confirm($validated['confirmation'], [self::BULK_CONFIRMATION]);

        $done = 0;
        $skipped = [];

        foreach (Registrant::query()->with('person')->whereIn('id', array_unique($request->array('ids')))->get() as $registrant) {
            try {
                $deleteRegistrant->handle($registrant, $request->user(), $validated['reason'], (bool) ($validated['delete_account'] ?? false));
                $done++;
            } catch (ValidationException $exception) {
                $skipped[] = $registrant->person->name.': '.(collect($exception->errors())->flatten()->first() ?? 'Tidak bisa dihapus');
            } catch (Throwable $exception) {
                report($exception);
                $skipped[] = $registrant->person->name.': Gagal, coba lagi';
            }
        }

        $message = "{$done} pendaftar dihapus".($skipped === [] ? '.' : ', '.count($skipped).' dilewati: '.implode('; ', array_slice($skipped, 0, 5)).'.');
        Inertia::flash('toast', ['type' => $skipped === [] ? 'success' : 'warning', 'message' => $message]);

        return back();
    }

    /**
     * Deleting is permanent, so the staff member has to type the child's name (or {@see self::BULK_CONFIRMATION} for
     * a bulk delete), ignoring case and surrounding spaces.
     *
     * @param  list<string>  $accepted
     *
     * @throws ValidationException
     */
    private function confirm(string $typed, array $accepted): void
    {
        $normalize = fn (string $value): string => mb_strtolower(preg_replace('/\s+/u', ' ', trim($value)) ?? '');

        if (! in_array($normalize($typed), array_map($normalize, $accepted), true)) {
            throw ValidationException::withMessages(['confirmation' => 'Ketikan tidak cocok, jadi belum ada yang dihapus.']);
        }
    }

    /**
     * @return array{reason: string, confirmation: string, delete_account?: bool, ids?: list<int|string>}
     */
    private function validated(Request $request, bool $withIds = false): array
    {
        return $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'confirmation' => ['required', 'string', 'max:255'],
            'delete_account' => ['sometimes', 'boolean'],
            ...($withIds ? ['ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_IDS], 'ids.*' => ['integer']] : []),
        ], [
            'reason.required' => 'Tulis alasan menghapus pendaftar.',
            'confirmation.required' => 'Ketik nama untuk memastikan penghapusan permanen.',
            'ids.required' => 'Pilih minimal satu pendaftar.',
            'ids.max' => 'Paling banyak '.self::MAX_IDS.' pendaftar sekali hapus.',
        ], ['reason' => 'Alasan', 'ids' => 'Pendaftar', 'confirmation' => 'Konfirmasi']);
    }
}
