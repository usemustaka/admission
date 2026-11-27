<?php

namespace App\Http\Requests\Admin\Admission;

use App\Http\Requests\Portal\StoreRegistrantDocumentRequest;

/**
 * The same file rules as the parent's upload, for staff who replace a file on the parent's behalf.
 */
class StoreStaffRegistrantDocumentRequest extends StoreRegistrantDocumentRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('replaceDocument', $this->route('registrant'));
    }
}
