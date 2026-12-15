<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SopVideo;
use App\Services\ActivityLogger;
use App\Support\Mp4Check;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Admin > Leave > SOP videos. Big videos go up in small pieces (sop-upload.js: 1 MB requests, so PHP's upload and
 * post limits never matter, and a dropped connection resumes from the last piece). Or HR copies the file with cPanel
 * File Manager into storage/app/private/sop/incoming/ and picks it here. Files stay on the private disk.
 */
class SopVideoAdminController extends Controller
{
    private const TMP = 'sop/tmp';

    private const INCOMING = 'sop/incoming';

    public function index(Request $request)
    {
        $this->allow($request);
        SopVideo::adoptLegacy();
        $disk = Storage::disk(SopVideo::DISK);
        // Unfinished uploads older than a day are dropped.
        foreach ($disk->files(self::TMP) as $f) {
            if ($disk->lastModified($f) < now()->subDay()->getTimestamp()) {
                $disk->delete($f);
            }
        }

        return view('admin.leave-board.sop', [
            'tab' => 'sop',
            'videos' => SopVideo::orderBy('sort_order')->orderBy('id')->get(),
            'incoming' => collect($disk->files(self::INCOMING))->filter(fn ($f) => str_ends_with(strtolower($f), '.mp4'))
                ->map(fn ($f) => ['name' => basename($f), 'size' => $disk->size($f)])->values(),
            'incomingPath' => 'storage/app/private/'.self::INCOMING.'/',
            'limits' => [
                'upload_max_filesize' => ini_get('upload_max_filesize'),
                'post_max_size' => ini_get('post_max_size'),
                'max_execution_time' => ini_get('max_execution_time').' s',
                'memory_limit' => ini_get('memory_limit'),
                'free disk space' => ($free = @disk_free_space($disk->path(''))) ? round($free / 1048576).' MB' : 'unknown',
            ],
            'maxMb' => config('attendance.sop.max_mb'),
            'chunkBytes' => config('attendance.sop.chunk_kb') * 1024,
        ]);
    }

    // ---------- chunked upload: init -> chunk... -> finish (status gives the offset to resume) ----------

    public function init(Request $request)
    {
        $this->allow($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200', 'regex:/\.mp4$/i'],
            'size' => ['required', 'integer', 'min:1', 'max:'.config('attendance.sop.max_mb') * 1048576],
            'title' => ['nullable', 'string', 'max:120'],
            'replace' => ['nullable', 'integer', 'exists:sop_videos,id'],
        ], ['name.regex' => 'Choose an .mp4 file.', 'size.max' => 'The video is larger than '.config('attendance.sop.max_mb').' MB.']);
        $token = Str::random(40);
        $disk = Storage::disk(SopVideo::DISK);
        $disk->put(self::TMP."/{$token}.part", '');
        $disk->put(self::TMP."/{$token}.json", json_encode($data + ['user_id' => $request->user()->id]));

        return response()->json(['token' => $token, 'offset' => 0]);
    }

    public function status(Request $request, string $token)
    {
        [, $part] = $this->upload($request, $token);

        return response()->json(['offset' => filesize($part)]);
    }

    public function chunk(Request $request, string $token)
    {
        [$meta, $part] = $this->upload($request, $token);
        $offset = (int) $request->header('X-Offset', '-1');
        clearstatcache(true, $part);
        $have = filesize($part);
        if ($offset !== $have) {
            return response()->json(['offset' => $have, 'message' => 'Out of step: resume from the server offset.'], 409);
        }
        $body = $request->getContent();
        if ($body === '' || strlen($body) > config('attendance.sop.chunk_kb') * 1024 || $have + strlen($body) > $meta['size']) {
            return response()->json(['offset' => $have, 'message' => 'Bad piece.'], 422);
        }
        file_put_contents($part, $body, FILE_APPEND | LOCK_EX);

        return response()->json(['offset' => $have + strlen($body)]);
    }

    public function finish(Request $request, string $token)
    {
        [$meta, $part] = $this->upload($request, $token);
        $disk = Storage::disk(SopVideo::DISK);
        try {
            if (filesize($part) !== (int) $meta['size']) {
                throw ValidationException::withMessages(['video' => 'The upload is not complete. Choose the file again to resume.']);
            }
            $video = $this->store($request, $part, $meta['name'], $meta['title'] ?? null, $meta['replace'] ?? null);
        } catch (ValidationException $e) {
            $disk->delete([self::TMP."/{$token}.part", self::TMP."/{$token}.json"]);

            return response()->json(['message' => collect($e->errors())->flatten()->first()], 422);
        }
        $disk->delete(self::TMP."/{$token}.json");

        return response()->json(['message' => 'Saved: '.$video->title.'. '.$video->check_note, 'reload' => true]);
    }

    /** "Pick from folder": a file HR copied into storage/app/private/sop/incoming/ with cPanel File Manager. */
    public function import(Request $request)
    {
        $this->allow($request);
        $data = $request->validate(['file' => ['required', 'string', 'max:200'], 'title' => ['nullable', 'string', 'max:120'],
            'replace' => ['nullable', 'integer', 'exists:sop_videos,id']]);
        $name = basename($data['file']); // no ../ out of the folder
        $path = self::INCOMING.'/'.$name;
        abort_unless(str_ends_with(strtolower($name), '.mp4') && Storage::disk(SopVideo::DISK)->exists($path), 404);
        $video = $this->store($request, Storage::disk(SopVideo::DISK)->path($path), $name, $data['title'] ?? null, $data['replace'] ?? null);

        return back()->with('status', 'Saved: '.$video->title.'. '.$video->check_note);
    }

    public function update(Request $request, SopVideo $video)
    {
        $this->allow($request);
        $data = $request->validate(['title' => ['required', 'string', 'max:120'], 'active' => ['nullable', 'boolean']]);
        $new = ['title' => $data['title'], 'active' => $request->boolean('active')];
        $old = $video->only(array_keys($new));
        if ($old != $new) {
            $video->update($new);
            ActivityLogger::audit('sop_video.updated', $video, $old, $new);
        }

        return back()->with('status', 'Saved.');
    }

    public function move(Request $request, SopVideo $video, string $direction)
    {
        $this->allow($request);
        $list = SopVideo::orderBy('sort_order')->orderBy('id')->get()->values()->all();
        $i = array_search($video->id, array_map(fn ($v) => $v->id, $list), true);
        $j = $direction === 'up' ? $i - 1 : $i + 1;
        if (isset($list[$j])) {
            [$list[$i], $list[$j]] = [$list[$j], $list[$i]];
            foreach ($list as $n => $v) {
                if ($v->sort_order !== $n + 1) {
                    $v->update(['sort_order' => $n + 1]);
                }
            }
            ActivityLogger::audit('sop_video.reordered', $video, null, ['order' => array_map(fn ($v) => $v->id, $list)]);
        }

        return back();
    }

    public function destroy(Request $request, SopVideo $video)
    {
        $this->allow($request);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        Storage::disk(SopVideo::DISK)->delete($video->path);
        ActivityLogger::audit('sop_video.deleted', $video, $video->only(['title', 'path', 'original_name', 'size']), null, $data['reason']);
        $video->delete();

        return back()->with('status', 'Video deleted.');
    }

    /** Checks the file by content, moves it to sop/<random>.mp4 and adds a video or replaces one (old file deleted). */
    private function store(Request $request, string $from, string $name, ?string $title, ?int $replace): SopVideo
    {
        $check = Mp4Check::inspect($from);
        if (! $check['ok']) {
            throw ValidationException::withMessages(['video' => $check['error']]);
        }
        $disk = Storage::disk(SopVideo::DISK);
        $path = 'sop/'.Str::random(24).'.mp4';
        $size = filesize($from);
        if (! @rename($from, $disk->path($path))) {
            throw ValidationException::withMessages(['video' => 'The file could not be moved into place (disk full or permissions).']);
        }
        $fields = ['path' => $path, 'original_name' => $name, 'size' => $size, 'plays_on_iphone' => $check['plays_on_iphone'],
            'check_note' => $check['note'], 'uploaded_by' => $request->user()->id];
        if ($replace && ($video = SopVideo::find($replace))) {
            $old = $video->only(['path', 'original_name', 'size']);
            $video->update($fields + ($title ? ['title' => $title] : []));
            if ($old['path'] !== $path) {
                $disk->delete($old['path']);
            }
            ActivityLogger::audit('sop_video.replaced', $video, $old, $video->only(['path', 'original_name', 'size', 'title']));

            return $video;
        }
        $video = SopVideo::create($fields + ['title' => $title ?: pathinfo($name, PATHINFO_FILENAME),
            'sort_order' => (int) SopVideo::max('sort_order') + 1, 'active' => true]);
        ActivityLogger::audit('sop_video.added', $video, null, $video->only(['title', 'path', 'original_name', 'size']));

        return $video;
    }

    /** @return array{0: array, 1: string} the upload's meta and its .part path; only the user who started it. */
    private function upload(Request $request, string $token): array
    {
        $this->allow($request);
        abort_unless(preg_match('/^[A-Za-z0-9]{40}$/', $token), 404);
        $disk = Storage::disk(SopVideo::DISK);
        abort_unless($disk->exists(self::TMP."/{$token}.json") && $disk->exists(self::TMP."/{$token}.part"), 404);
        $meta = json_decode($disk->get(self::TMP."/{$token}.json"), true);
        abort_unless(($meta['user_id'] ?? null) === $request->user()->id, 403);

        return [$meta, $disk->path(self::TMP."/{$token}.part")];
    }

    private function allow(Request $request): void
    {
        abort_unless($request->user()->can('manage-employees'), 403);
    }
}
