<?php

namespace App\Http\Controllers\Admin\Admission;

use App\Actions\Documents\SaveRegistrantDocument;
use App\Actions\Notes\WritePersonAuditNote;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Admission\StoreStaffRegistrantDocumentRequest;
use App\Models\Registrant;
use App\Support\DocumentKind;
use App\Support\RegistrantDocuments;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

class RegistrantDocumentReplaceController extends Controller
{
    /**
     * Upload a file for the parent, or overwrite the one in that slot, whatever the status of the registration. A
     * private note on the child records who did it and which file it replaced.
     */
    public function store(StoreStaffRegistrantDocumentRequest $request, Registrant $registrant, SaveRegistrantDocument $saveRegistrantDocument, WritePersonAuditNote $writeAuditNote): RedirectResponse
    {
        $kind = DocumentKind::resolve($registrant, $request->string('type')->toString());

        if ($kind === null || ! RegistrantDocuments::accepts($registrant, $kind)) {
            return back()->withErrors(['type' => 'Berkas ini tidak diminta untuk pendaftaran ini.']);
        }

        $slot = $request->filled('slot') ? $request->integer('slot') : null;
        $replaced = $slot === null ? null : $registrant->documents()->where('type', $kind->key)->where('slot', $slot)->first();

        $document = $saveRegistrantDocument->handle($registrant, $kind, $request->file('file'), $slot, $request->user());

        $registrant->loadMissing('person');
        $writeAuditNote->handle(
            $registrant->person,
            $request->user(),
            "Berkas {$kind->label} ({$kind->slotLabel($document->slot)}) ".($replaced === null ? 'diunggah' : "diganti (sebelumnya \"{$replaced->original_name}\")")." oleh {$request->user()->name} atas nama orang tua: \"{$document->original_name}\".",
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => $replaced === null ? 'Berkas sudah diunggah.' : 'Berkas sudah diganti.']);

        return back();
    }
}
