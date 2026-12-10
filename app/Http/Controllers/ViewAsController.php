<?php

namespace App\Http\Controllers;

use App\Services\Support\ViewAs;
use Illuminate\Http\RedirectResponse;

/** Ends an admin's View as, back to their own account. */
class ViewAsController
{
    public function __invoke(ViewAs $viewAs): RedirectResponse
    {
        abort_unless($viewAs->isActive(), 403);

        return redirect()->to($viewAs->stop());
    }
}
