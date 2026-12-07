<?php

namespace App\Http\Controllers;

use App\Models\PolicyDocument;
use App\Models\User;
use App\Services\PolicyServiceClient;
use App\Services\PolicyServiceException;
use App\Services\PolicyText;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Policy portal. Rules:
 *  - HR only (in HR Lite: the real permission check)
 *  - the company always comes from the logged-in user, never from the request
 *  - every lookup is limited to that company, so another company's id is simply "not found"
 *  - nothing is searchable until a human has reviewed the extracted text and approved it
 */
class PolicyPortalController extends Controller
{
    public function __construct(private PolicyServiceClient $service)
    {
    }

    public function index(Request $request)
    {
        $user = $this->hr($request);

        return view('policies.index', [
            'user' => $user,
            'company' => $this->companyName($user),
            'documents' => PolicyDocument::where('company_id', $user->company_id)->orderByDesc('updated_at')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $user = $this->hr($request);

        $data = $request->validate([
            'file' => ['required', 'file', 'max:10240', function ($attribute, $value, $fail) {
                if (! $value instanceof UploadedFile) {
                    return;
                }
                $ext = strtolower($value->getClientOriginalExtension());
                if (! in_array($ext, ['pdf', 'md', 'txt'], true)) {
                    $fail('The file must be a PDF, .md or .txt file.');

                    return;
                }
                if ($ext === 'pdf' && ! str_starts_with((string) file_get_contents($value->getRealPath(), false, null, 0, 5), '%PDF')) {
                    $fail('This file is not a real PDF.');
                }
            }],
            'title' => ['nullable', 'string', 'max:150'],
            'visibility' => ['required', 'in:all,managers,hr'],
            'effective_date' => ['nullable', 'date'],
        ]);

        /** @var UploadedFile $file */
        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension());
        $fileName = $this->cleanName($file->getClientOriginalName());
        $bytes = (string) file_get_contents($file->getRealPath());

        try {
            if ($ext === 'pdf') {
                [$pages, $method] = $this->service->extract($fileName, $bytes);
            } else {
                if (! mb_check_encoding($bytes, 'UTF-8')) {
                    return back()->withInput()->withErrors(['file' => 'Text files must be saved as UTF-8.']);
                }
                $pages = PolicyText::pages((string) preg_replace('/^\xEF\xBB\xBF/', '', $bytes));
                $method = 'text';
            }
        } catch (PolicyServiceException $e) {
            return back()->withInput()->withErrors(['file' => $e->getMessage()]);
        }

        if (! $pages) {
            return back()->withInput()->withErrors(['file' => 'No text was found in this file.']);
        }

        $existing = PolicyDocument::where('company_id', $user->company_id)->where('file_name', $fileName)->first();
        $stored = $file->storeAs('policies/' . $user->company_id, Str::random(40) . '.' . $ext);

        // Same file name = a new version. The old version stays searchable until this one is approved.
        $doc = PolicyDocument::updateOrCreate(
            ['company_id' => $user->company_id, 'file_name' => $fileName],
            [
                'title' => ($data['title'] ?? '') !== '' ? $data['title'] : pathinfo($fileName, PATHINFO_FILENAME),
                'stored_path' => $stored,
                'visibility' => $data['visibility'],
                'effective_date' => $data['effective_date'] ?? null,
                'status' => 'needs_review',
                'extraction' => $method,
                'extracted_text' => PolicyText::fromPages($pages),
                'error' => null,
                'uploaded_by' => $user->id,
            ],
        );
        if ($existing && $existing->stored_path && $existing->stored_path !== $stored) {
            Storage::delete($existing->stored_path);
        }

        Log::info('policy.upload', ['user_id' => $user->id, 'company_id' => $user->company_id, 'file' => $fileName, 'extraction' => $method]);

        return redirect('/policies/' . $doc->id)->with('notice', 'Uploaded. Read the text below, fix any mistakes, then approve.');
    }

    public function review(Request $request, int $id)
    {
        $user = $this->hr($request);

        return view('policies.review', [
            'user' => $user,
            'company' => $this->companyName($user),
            'doc' => $this->find($user, $id),
        ]);
    }

    public function approve(Request $request, int $id)
    {
        $user = $this->hr($request);
        $doc = $this->find($user, $id);
        $data = $request->validate(['extracted_text' => ['required', 'string', 'max:500000']]);

        $pages = PolicyText::pages($data['extracted_text']);
        if (! $pages) {
            return back()->withInput()->withErrors(['extracted_text' => 'There is no text to publish.']);
        }

        try {
            $chunks = $this->service->ingest($doc, $pages);
        } catch (PolicyServiceException $e) {
            $doc->update(['extracted_text' => PolicyText::fromPages($pages), 'error' => $e->getMessage()]);

            return back()->withInput()->withErrors(['extracted_text' => 'Not published: ' . $e->getMessage()]);
        }

        $doc->update([
            'extracted_text' => PolicyText::fromPages($pages),
            'status' => 'live',
            'error' => null,
            'indexed_at' => now(),
        ]);
        Log::info('policy.approve', ['user_id' => $user->id, 'company_id' => $user->company_id, 'file' => $doc->file_name, 'sections' => $chunks]);

        return redirect('/policies')->with('notice', "'{$doc->title}' is live ({$chunks} sections).");
    }

    public function delete(Request $request, int $id)
    {
        $user = $this->hr($request);
        $doc = $this->find($user, $id);

        if ($doc->indexed_at) { // only call the search service if something was published
            try {
                $this->service->delete($doc);
            } catch (PolicyServiceException $e) {
                return back()->withErrors(['delete' => 'Not deleted: ' . $e->getMessage()]);
            }
        }
        if ($doc->stored_path) {
            Storage::delete($doc->stored_path);
        }
        $doc->delete();
        Log::info('policy.delete', ['user_id' => $user->id, 'company_id' => $user->company_id, 'file' => $doc->file_name]);

        return redirect('/policies')->with('notice', 'Deleted.');
    }

    // ------------------------------------------------------------------ helpers

    /** DEMO: the user comes from the session. In HR Lite use the authenticated user and the real permission. */
    private function hr(Request $request): User
    {
        $user = User::find($request->session()->get('demo_user_id'));
        abort_unless($user && $user->role === 'HR', 403, 'Only HR can manage policies.');

        return $user;
    }

    private function find(User $user, int $id): PolicyDocument
    {
        return PolicyDocument::where('company_id', $user->company_id)->findOrFail($id);
    }

    private function companyName(User $user): string
    {
        return (string) config('policy.company_names.' . $user->company_id, 'Company ' . $user->company_id);
    }

    private function cleanName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = (string) preg_replace('/[^\p{L}\p{M}\p{N}._ -]/u', '_', $name);

        return mb_substr($name, 0, 120);
    }
}
