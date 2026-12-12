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

        return view('system-update.index', [
            'result' => $result,
            'canRun' => $canRun,
            'cannotRunReason' => $why,
            'state' => $this->updater->status(),
            'log' => $this->updater->logTail(),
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

        [$can, $why] = $this->updater->webRunnable();
        if (! $can) {
            return redirect()->route('system-update.index')->withErrors(['run' => $why.' Use the commands below instead.']);
        }
        if (($this->updater->status()['state'] ?? '') === 'running') {
            return redirect()->route('system-update.index')->withErrors(['run' => 'An update is already running.']);
        }
        $checks = $this->updater->preflight();
        if (! $this->updater->preflightOk($checks)) {
            return redirect()->route('system-update.index')->withErrors(['run' => 'The preflight checks failed, so nothing was started.']);
        }

        $secret = $this->updater->startInBackground($data['tag'], true);

        return redirect()->route('system-update.index')->with('status', 'The update to '.$data['tag'].' was started.')->with('bypass', $secret);
    }

    public function status(): JsonResponse
    {
        $s = $this->updater->status();
        unset($s['secret']);

        return response()->json(['state' => $s, 'log' => $this->updater->logTail()]);
    }
}
