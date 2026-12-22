<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Models\Video;
use App\Services\VideoDownloadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Lets platform admins see a tenant's videos and download them as MP4.
 *
 * Every Video query drops the tenant scope: it filters by the logged-in user's tenant,
 * and an admin belongs to a different tenant from the videos it manages.
 */
class AdminVideoController extends Controller
{
    public function __construct(private VideoDownloadService $downloads)
    {
    }

    public function index(Request $request, string $id): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);

        $query = Video::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->latest();

        if ($request->filled('search')) {
            $query->where('title', 'like', '%'.$request->search.'%');
        }

        $videos = $query->paginate((int) $request->get('per_page', 10));

        return response()->json([
            'videos' => $videos->getCollection()->map(fn (Video $video) => [
                'id' => $video->id,
                'title' => $video->title,
                'status' => $video->status,
                'duration_seconds' => $video->duration_seconds,
                'size_bytes' => $video->size_bytes,
                'created_at' => $video->created_at?->toISOString(),
                'source' => $this->downloads->source($video),
                'can_download' => $this->downloads->canDownload($video),
                'download' => $this->downloads->state($video),
            ])->values(),
            'pagination' => [
                'current_page' => $videos->currentPage(),
                'last_page' => $videos->lastPage(),
                'per_page' => $videos->perPage(),
                'total' => $videos->total(),
            ],
        ]);
    }

    public function downloadStatus(string $id): JsonResponse
    {
        $video = $this->findVideo($id);

        return response()->json($this->withUrl($video, $this->downloads->state($video)));
    }

    public function startDownload(string $id): JsonResponse
    {
        $video = $this->findVideo($id);

        if (! $this->downloads->canDownload($video)) {
            return response()->json(['message' => 'This video cannot be downloaded.'], 422);
        }

        $state = $this->downloads->start($video);

        return response()->json(
            $this->withUrl($video, $state),
            $state['status'] === 'ready' ? 200 : 202
        );
    }

    public function downloadFile(string $id): BinaryFileResponse
    {
        $video = $this->findVideo($id);
        $path = $this->downloads->readyFilePath($video);

        abort_unless($path, 404);

        return response()->download($path, $this->downloads->downloadName($video));
    }

    private function findVideo(string $id): Video
    {
        return Video::withoutGlobalScope('tenant')->findOrFail($id);
    }

    private function withUrl(Video $video, array $state): array
    {
        if ($state['status'] === 'ready') {
            $state['url'] = route('admin.videos.download', $video->id);
        }

        return $state;
    }
}
