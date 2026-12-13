<?php

namespace App\Http\Controllers;

use App\Services\Update\UpdateChecker;
use App\Services\Update\Updater;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SystemUpdateController extends Controller
{
    public function __construct(private UpdateChecker $checker, private Updater $updater) {}

    public function index()
    {
        $result = $this->checker->check();
        [$canRun, $why] = $this->updater->webRunnable();

        $status = $this->updater->publicStatus();
        $active = in_array($status['state'], ['starting', 'running'], true);
        $failed = $this->updater->isCurrentFailure($this->updater->status(), (string) $result['installed']);
        $last = ($active || $failed) ? null : $this->updater->lastUpdate();

        return view('system-update.index', [
            'result' => $result,
            'canRun' => $canRun,
            'cannotRunReason' => $why,
            'status' => $status,
            'active' => $active,
            'failed' => $failed,
            'last' => $last ? ['from' => $last['from'] ?? '', 'target' => $last['target'], 'finished_at' => $last['finished_at']] : null,
            'log' => ($active || $failed) ? $this->updater->logTail() : '',
            'previous' => $this->updater->rollbackTarget((string) $result['installed']),
        ]);
    }

    public function check()
    {
        $result = $this->checker->check(true);
        if ($result['rate_limited']) {
            return redirect()->route('system-update.index')->with('status', 'The check was already run less than a minute ago. The saved result is shown.');
        }

        return redirect()->route('system-update.index')->with('status', $result['status'] === 'error' ? 'GitHub could not be checked: '.$result['message'] : 'Checked GitHub just now.');
    }

    public function run(Request $request)
    {
        $data = $request->validate([
            'tag' => ['required', 'string', 'max:64', 'regex:'.Updater::TAG_PATTERN],
        ]);

        $refuse = function (string $message) use ($request) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 422);
            }

            return redirect()->route('system-update.index')->withErrors(['run' => $message]);
        };

        $latest = $this->checker->check();
        if (! empty($latest['broken']) && ($latest['release']['tag'] ?? null) === $data['tag']) {
            return $refuse('Release '.$data['tag'].' is broken: its version file says "'.$latest['tag_version'].'". Nothing was changed.');
        }

        [$can, $why] = $this->updater->webRunnable();
        if (! $can) {
            return $refuse($why);
        }
        if (in_array($this->updater->status()['state'] ?? '', ['starting', 'running'], true)) {
            return $refuse('An update is already running.');
        }
        $checks = $this->updater->preflight();
        if (! $this->updater->preflightOk($checks)) {
            return $refuse('The preflight checks failed, so nothing was started.');
        }

        $this->updater->startInBackground($data['tag'], true);

        if ($request->expectsJson()) {
            return response()->json(['started' => true, 'status' => $this->updater->publicStatus()]);
        }

        return redirect()->route('system-update.index')->with('status', 'The update to '.$data['tag'].' was started.');
    }

    /** Cancel the running update at its next safe point. */
    public function cancel(Request $request): JsonResponse
    {
        [$ok, $message] = $this->updater->requestCancel();

        return response()->json(['cancelled' => $ok, 'message' => $message, 'status' => $this->updater->publicStatus()], $ok ? 200 : 422);
    }

    /** Roll back to the version that was installed before the last update. The page asks for confirmation in a modal first. */
    public function rollback(Request $request)
    {
        $refuse = function (string $message) use ($request) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 422);
            }

            return redirect()->route('system-update.index')->withErrors(['run' => $message]);
        };

        [$can, $why] = $this->updater->webRunnable();
        if (! $can) {
            return $refuse($why);
        }
        if (in_array($this->updater->status()['state'] ?? '', ['starting', 'running'], true)) {
            return $refuse('An update is already running.');
        }
        if ($problem = $this->updater->rollbackProblem()) {
            return $refuse($problem.' Nothing was changed.');
        }
        if (! $this->updater->preflightOk($this->updater->preflight())) {
            return $refuse('The preflight checks failed, so nothing was started.');
        }

        $this->updater->startRollbackInBackground();

        if ($request->expectsJson()) {
            return response()->json(['started' => true, 'status' => $this->updater->publicStatus()]);
        }

        return redirect()->route('system-update.index')->with('status', 'The rollback was started.');
    }

    public function status(): JsonResponse
    {
        // Only state, step, total, percent and message: no secrets and no paths.
        $installed = (string) config('signage.version');
        $prev = $this->updater->rollbackTarget($installed);

        return response()->json($this->updater->publicStatus() + ['log' => $this->updater->logTail(), 'rollback' => $prev ? ['available' => true, 'version' => $prev['version'], 'tag' => $prev['tag']] : ['available' => false]]);
    }
}
