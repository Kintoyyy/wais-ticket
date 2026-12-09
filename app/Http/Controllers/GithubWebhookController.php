<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * GitHub calls this when new code is pushed. All it does is leave a note for the server, which runs deploy.sh.
 * The website can't run that itself, so breaking into it doesn't give anyone the server.
 */
class GithubWebhookController
{
    public function __invoke(Request $request): Response
    {
        $secret = config('services.github.webhook_secret');
        abort_if(blank($secret), 404);
        abort_unless(hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $secret), (string) $request->header('X-Hub-Signature-256')), 403);

        if ($request->header('X-GitHub-Event') !== 'push') {
            return response('Connected. Only pushes do anything.');
        }

        // Nothing GitHub sent is used: the server works out what is new by itself.
        touch(config('services.github.note'));

        return response('The server will update itself.', 202);
    }
}
