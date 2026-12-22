<?php

namespace App\Http\Controllers;

use App\Models\Video;
use App\Services\BunnyVideoStatusService;
use App\Services\PlanService;
use App\Services\VideoDownloadService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Yajra\DataTables\Facades\DataTables;
use OpenApi\Attributes as OA;

#[OA\Info(version: "1.0.0", title: "Stream Video Platform Mobile API")]
#[OA\Server(url: L5_SWAGGER_CONST_HOST, description: "API Server")]
#[OA\SecurityScheme(securityScheme: "bearerAuth", type: "http", scheme: "bearer")]
class VideoController extends Controller
{
    public function __construct(
        private PlanService $planService
    ) {}

    private function hasValidVideoToken(Video $video, ?string $token): bool
    {
        if (! $token) {
            return false;
        }

        if (\Illuminate\Support\Facades\Cache::has("video_token_{$video->id}_{$token}")) {
            return true;
        }

        $expectedToken = \Illuminate\Support\Facades\Cache::get("video_token_{$video->id}");

        return $expectedToken && hash_equals($expectedToken, $token);
    }

    /**
     * Registers a view (once per session) and reports whether the tenant's
     * plan still has bandwidth left to serve it. This is the only gate we
     * have on Bunny/Cloudflare traffic, since playback happens directly
     * against the CDN and never touches our servers again after this call.
     */
    private function canServeStream(Video $video): bool
    {
        $tenant = $video->tenant;

        if ($tenant && !$this->planService->canStreamVideo($tenant)) {
            return false;
        }

        $sessionKey = "video_view_{$video->id}";
        if (!session()->has($sessionKey)) {
            $video->increment('views');
            session()->put($sessionKey, true);
        }

        return true;
    }

    public function index(Request $request, BunnyVideoStatusService $bunnyVideos, VideoDownloadService $downloads)
    {
        // Real-time Bunny Stream Sync (Lazy check on dashboard load/poll)
        // Now dispatched to a background job to avoid slowing down the AJAX datatables request.
        \App\Jobs\SyncBunnyVideoStatuses::dispatchAfterResponse();

        $query = Video::where('tenant_id', $request->user()->tenant_id)->with('tenant');

        return DataTables::of($query)
            ->addColumn('thumbnail', function($video) {
                $thumbnail = null;
                if ($video->cloudflare_uid) {
                    $cfDomain = env('CLOUDFLARE_CUSTOMER_DOMAIN', 'customer-zetj589d76kngmjr.cloudflarestream.com');
                    $thumbnail = "https://{$cfDomain}/{$video->cloudflare_uid}/thumbnails/thumbnail.jpg";
                } elseif ($video->bunny_video_id) {
                    $thumbnail = $video->bunnySignedUrl('thumbnail.jpg');
                } elseif ($video->status === 'ready') {
                    $thumbnail = url("/api/videos/{$video->id}/thumbnail");
                }
                return $thumbnail;
            })
            ->addColumn('date', function($video) {
                return $video->created_at->diffForHumans();
            })
            ->addColumn('duration', function($video) {
                return $video->duration_seconds ? gmdate($video->duration_seconds >= 3600 ? "H:i:s" : "i:s", $video->duration_seconds) : '--:--';
            })
            ->addColumn('can_download', fn ($video) => $downloads->canDownload($video))
            ->addColumn('download', fn ($video) => $downloads->state($video))
            ->with('processing_count', Video::where('status', 'processing')->count())
            ->make(true);
    }

    #[OA\Get(path: "/public/videos/{id}", summary: "Get public video metadata and tenant branding", tags: ["Mobile App Integration"])]
    #[OA\Parameter(name: "id", in: "path", required: true, description: "UUID of the video", schema: new OA\Schema(type: "string"))]
    #[OA\Response(response: 200, description: "Successful operation", content: new OA\JsonContent(
        properties: [
            new OA\Property(property: "id", type: "string"),
            new OA\Property(property: "title", type: "string"),
            new OA\Property(property: "duration", type: "integer", nullable: true),
            new OA\Property(property: "views", type: "integer"),
            new OA\Property(property: "privacy", type: "string"),
            new OA\Property(property: "thumbnail_url", type: "string"),
            new OA\Property(property: "stream_url", type: "string"),
            new OA\Property(property: "branding", type: "object", properties: [
                new OA\Property(property: "primary_color", type: "string", nullable: true),
                new OA\Property(property: "logo_url", type: "string", nullable: true)
            ])
        ]
    ))]
    #[OA\Response(response: 403, description: "Forbidden")]
    #[OA\Response(response: 404, description: "Not Found")]
    public function publicShow($id, BunnyVideoStatusService $bunnyVideos)
    {
        $video = Video::with('tenant')->findOrFail($id);

        if ($video->status === 'processing' && $video->bunny_video_id) {
            $bunnyVideos->syncFromBunny($video);
            $video = $video->fresh('tenant') ?? $video;
        }

        $tokenParam = request('token');
        $hasValidToken = $this->hasValidVideoToken($video, $tokenParam);

        if ($video->privacy === 'private' && !auth('sanctum')->check() && !$hasValidToken) {
            abort(403, 'This video is private.');
        }

        $thumbnailUrl = null;
        $streamUrl = null;
        $bandwidthLimitReached = false;

        if ($video->cloudflare_uid) {
            $cfDomain = env('CLOUDFLARE_CUSTOMER_DOMAIN', 'customer-zetj589d76kngmjr.cloudflarestream.com');
            $thumbnailUrl = "https://{$cfDomain}/{$video->cloudflare_uid}/thumbnails/thumbnail.jpg";
            if ($video->status === 'ready') {
                if ($this->canServeStream($video)) {
                    $streamUrl = "https://{$cfDomain}/{$video->cloudflare_uid}/manifest/video.m3u8";
                } else {
                    $bandwidthLimitReached = true;
                }
            }
        } elseif ($video->bunny_video_id) {
            $thumbnailUrl = $video->bunnySignedUrl('thumbnail.jpg');
            if ($video->status === 'ready') {
                if ($this->canServeStream($video)) {
                    $streamUrl = $video->bunnySignedUrl('playlist.m3u8');
                } else {
                    $bandwidthLimitReached = true;
                }
            }
        } elseif ($video->status === 'ready') {
            $thumbnailUrl = url("/api/videos/{$video->id}/thumbnail");
            if ($this->canServeStream($video)) {
                $streamUrl = url("/api/videos/{$video->id}/stream/playlist.m3u8");
            } else {
                $bandwidthLimitReached = true;
            }
        }

        if ($thumbnailUrl && $hasValidToken) {
            $thumbnailUrl .= (str_contains($thumbnailUrl, '?') ? '&' : '?') . "token={$tokenParam}";
        }
        if ($streamUrl && $hasValidToken) {
            $streamUrl .= (str_contains($streamUrl, '?') ? '&' : '?') . "token={$tokenParam}";
        }

        return response()->json([
            'id' => $video->id,
            'title' => $video->title,
            'duration' => $video->duration_seconds,
            'views' => $video->views,
            'privacy' => $video->privacy,
            'status' => $video->status,
            'thumbnail_url' => $thumbnailUrl,
            'stream_url' => $streamUrl,
            'bandwidth_limit_reached' => $bandwidthLimitReached,
            'branding' => [
                'primary_color' => $video->tenant->primary_color,
                'logo_url' => $video->tenant->logo_url,
            ]
        ]);
    }

    #[OA\Get(path: "/videos/{id}/thumbnail", summary: "Get video thumbnail", tags: ["Mobile App Integration"])]
    #[OA\Parameter(name: "id", in: "path", required: true, description: "UUID of the video", schema: new OA\Schema(type: "string"))]
    #[OA\Response(response: 200, description: "Image binary data")]
    #[OA\Response(response: 403, description: "Forbidden")]
    #[OA\Response(response: 404, description: "Not Found")]
    public function thumbnail($id)
    {
        $video = Video::findOrFail($id);

        $tokenParam = request('token');
        $hasValidToken = $this->hasValidVideoToken($video, $tokenParam);

        if ($video->privacy === 'private' && !auth('sanctum')->check() && !$hasValidToken) {
            abort(403, 'This video is private.');
        }

        if ($video->cloudflare_uid) {
            $cfDomain = env('CLOUDFLARE_CUSTOMER_DOMAIN', 'customer-zetj589d76kngmjr.cloudflarestream.com');
            return redirect("https://{$cfDomain}/{$video->cloudflare_uid}/thumbnails/thumbnail.jpg");
        } elseif ($video->bunny_video_id) {
            return $this->bunnyThumbnail($video);
        }

        $path = "videos/{$video->tenant_id}/{$video->id}_data/thumbnail.jpg";
        
        if (Storage::disk('local')->exists($path)) {
            return response()->file(storage_path("app/private/" . $path));
        }
        
        return response()->json(['message' => 'Not found'], 404);
    }

    /**
     * The Bunny pull zone is referrer-protected: it serves files only to requests carrying an
     * allowed Referer, which a browser playing on our domain sends and a server or a mobile app
     * fetching an image does not. Redirecting there therefore gave every API client a 403 (and
     * the centres a grey placeholder), so the image is fetched here, with our own domain as the
     * referrer, and passed through.
     */
    private function bunnyThumbnail(Video $video)
    {
        $url = $video->bunnySignedUrl('thumbnail.jpg');

        abort_unless($url, 404);

        $response = Http::withHeaders(['Referer' => rtrim(config('app.url'), '/').'/'])
            ->timeout(15)
            ->get($url);

        // Not encoded yet, or gone: the caller shows its placeholder.
        abort_unless($response->successful(), 404);

        return response($response->body(), 200, [
            'Content-Type' => $response->header('Content-Type') ?: 'image/jpeg',
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    public function uploadThumbnail(Request $request, $id)
    {
        $video = Video::where('tenant_id', $request->user()->tenant_id)->findOrFail($id);

        $request->validate([
            'thumbnail' => 'required|image|mimes:jpeg,png,jpg,webp|max:2048',
        ]);

        if ($request->hasFile('thumbnail')) {
            $file = $request->file('thumbnail');
            $path = "videos/{$video->tenant_id}/{$video->id}_data/thumbnail.jpg";
            
            Storage::disk('local')->putFileAs(
                dirname($path), 
                $file, 
                'thumbnail.jpg'
            );

            // Using timestamp hack to bust frontend cache
            $video->touch(); 

            return response()->json([
                'message' => 'Thumbnail uploaded successfully', 
                'thumbnail_url' => url("/api/videos/{$video->id}/thumbnail?t=" . time())
            ]);
        }

        return response()->json(['message' => 'Upload failed'], 400);
    }

    public function update(Request $request, $id)
    {
        $video = Video::where('tenant_id', request()->user()->tenant_id)->findOrFail($id);

        $rules = [
            'title' => 'required|string|max:255',
        ];

        $tenant = $request->user()->tenant()->with('plan')->first();
        if ($tenant && $tenant->hasFeature('privacy_controls')) {
            $rules['privacy'] = 'sometimes|in:private,public,unlisted';
        }

        $request->validate($rules);

        $data = ['title' => $request->title];

        if ($request->has('privacy')) {
            $data['privacy'] = $request->privacy;
        }

        $video->update($data);

        return response()->json(['message' => 'Video updated successfully', 'video' => $video]);
    }

    public function destroy($id)
    {
        $video = Video::where('tenant_id', request()->user()->tenant_id)->findOrFail($id);

        if ($video->cloudflare_uid) {
            $accountId = config('video.cloudflare.account_id');
            $apiToken = config('video.cloudflare.api_token');
            if ($accountId && $apiToken) {
                try {
                    \Illuminate\Support\Facades\Http::withToken($apiToken)
                        ->withOptions(['verify' => false])
                        ->delete("https://api.cloudflare.com/client/v4/accounts/{$accountId}/stream/{$video->cloudflare_uid}");
                } catch (\Exception $e) {
                    \Illuminate\Support\Facades\Log::warning('Failed to delete video from Cloudflare: ' . $e->getMessage());
                }
            }
        } elseif ($video->bunny_video_id) {
            $libraryId = config('video.bunny.library_id');
            $apiKey = config('video.bunny.api_key');
            if ($libraryId && $apiKey) {
                try {
                    \Illuminate\Support\Facades\Http::withHeaders(['AccessKey' => $apiKey])
                        ->delete("https://video.bunnycdn.com/library/{$libraryId}/videos/{$video->bunny_video_id}");
                } catch (\Exception $e) {
                    \Illuminate\Support\Facades\Log::warning('Failed to delete video from Bunny Stream: ' . $e->getMessage());
                }
            }
        }

        Storage::disk('local')->deleteDirectory("videos/{$video->tenant_id}/{$video->id}_data");
        Storage::disk('local')->delete("videos/{$video->tenant_id}/{$video->id}.mp4");

        $video->delete();

        return response()->json(['message' => 'Video deleted successfully']);
    }

    #[OA\Get(path: "/videos/{id}/stream/{file}", summary: "Stream video file (HLS)", tags: ["Mobile App Integration"])]
    #[OA\Parameter(name: "id", in: "path", required: true, description: "UUID of the video", schema: new OA\Schema(type: "string"))]
    #[OA\Parameter(name: "file", in: "path", required: true, description: "Filename (e.g. playlist.m3u8)", schema: new OA\Schema(type: "string"))]
    #[OA\Response(response: 200, description: "HLS Manifest or TS Chunk")]
    #[OA\Response(response: 403, description: "Forbidden")]
    #[OA\Response(response: 404, description: "Not Found")]
    public function stream($id, $file)
    {
        $video = Video::findOrFail($id);
        
        $tokenParam = request('token');
        $hasValidToken = $this->hasValidVideoToken($video, $tokenParam);

        if ($video->privacy === 'private' && !auth('sanctum')->check() && !$hasValidToken) {
            abort(403, 'This video is private.');
        }

        if (basename($file) === 'playlist.m3u8' && !$this->canServeStream($video)) {
            abort(403, "Bandwidth limit reached for this video's plan.");
        }

        if ($video->cloudflare_uid && basename($file) === 'playlist.m3u8') {
            $cfDomain = env('CLOUDFLARE_CUSTOMER_DOMAIN', 'customer-zetj589d76kngmjr.cloudflarestream.com');
            return redirect("https://{$cfDomain}/{$video->cloudflare_uid}/manifest/video.m3u8");
        } elseif ($video->bunny_video_id && basename($file) === 'playlist.m3u8') {
            return redirect($video->bunnySignedUrl('playlist.m3u8'));
        }

        $file = basename($file);
        
        $allowedExtensions = ['m3u8', 'ts'];
        $extension = pathinfo($file, PATHINFO_EXTENSION);
        if (!in_array($extension, $allowedExtensions)) {
            abort(403, 'Invalid file type');
        }
        
        $path = "videos/{$video->tenant_id}/{$video->id}_data/hls/{$file}";
        
        $realPath = realpath(storage_path("app/private/" . $path));
        $allowedDir = realpath(storage_path("app/private/videos/{$video->tenant_id}/{$video->id}_data/hls"));
        
        if ($realPath === false || $allowedDir === false || strpos($realPath, $allowedDir) !== 0) {
            abort(403, 'Access denied');
        }
        
        if (!Storage::disk('local')->exists($path)) {
            abort(404);
        }
        
        $mime = 'application/vnd.apple.mpegurl';
        if (str_ends_with($file, '.ts')) {
            $mime = 'video/mp2t';
        }
        
        return response()->file(storage_path("app/private/" . $path), [
            'Content-Type' => $mime,
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }

    /**
     * Generate a one-time access token for a private video
     */
    public function generateToken(Request $request, $id)
    {
        $video = Video::where('tenant_id', $request->user()->tenant_id)->findOrFail($id);

        // Generate a random 32 character token
        $token = bin2hex(random_bytes(16));

        \Illuminate\Support\Facades\Cache::put("video_token_{$video->id}_{$token}", true, now()->addMinutes(10));

        return response()->json([
            'token' => $token,
            'expires_at' => now()->addMinutes(10)->toISOString(),
        ]);
    }
}
