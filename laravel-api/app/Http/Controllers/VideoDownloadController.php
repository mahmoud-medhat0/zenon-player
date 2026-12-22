<?php

namespace App\Http\Controllers;

use App\Models\Video;
use App\Services\PlanService;
use App\Services\VideoDownloadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * MP4 downloads from a tenant's own Library. Routes are gated by the video_download plan
 * feature; every lookup is scoped to the user's tenant.
 */
class VideoDownloadController extends Controller
{
    private const MAX_PREPARING_PER_TENANT = 3;

    public function __construct(
        private VideoDownloadService $downloads,
        private PlanService $planService,
    ) {
    }

    public function status(Request $request, string $id): JsonResponse
    {
        $video = $this->findVideo($request, $id);

        return response()->json($this->withUrl($video, $this->downloads->state($video)));
    }

    public function start(Request $request, string $id): JsonResponse
    {
        $video = $this->findVideo($request, $id);

        if (! $this->downloads->canDownload($video)) {
            return response()->json(['message' => __('This video cannot be downloaded.')], 422);
        }

        $state = $this->downloads->state($video);

        // Preparing pulls the whole rendition from the CDN, like a full view, so it is refused
        // once the plan's bandwidth is used up. A file that is already prepared costs nothing.
        if ($state['status'] !== 'ready' && ! $this->planService->canStreamVideo($video->tenant()->with('plan')->first())) {
            return response()->json([
                'message' => __("Your plan's bandwidth for this month is used up."),
                'code' => 'BANDWIDTH_LIMIT_REACHED',
            ], 403);
        }

        // Prepares share the queue with every tenant's imports and webhooks, so one tenant
        // may only have a few running at once.
        if (! in_array($state['status'], ['ready', 'preparing'], true)
            && $this->downloads->preparingCount($video->tenant_id) >= self::MAX_PREPARING_PER_TENANT) {
            return response()->json([
                'message' => __('Wait for your other downloads to finish preparing.'),
                'code' => 'TOO_MANY_DOWNLOADS',
            ], 429);
        }

        $state = $this->downloads->start($video);

        return response()->json(
            $this->withUrl($video, $state),
            $state['status'] === 'ready' ? 200 : 202
        );
    }

    public function file(Request $request, string $id): BinaryFileResponse
    {
        $video = $this->findVideo($request, $id);
        $path = $this->downloads->readyFilePath($video);

        abort_unless($path, 404);

        return response()->download($path, $this->downloads->downloadName($video));
    }

    private function findVideo(Request $request, string $id): Video
    {
        return Video::where('tenant_id', $request->user()->tenant_id)->findOrFail($id);
    }

    private function withUrl(Video $video, array $state): array
    {
        if ($state['status'] === 'ready') {
            $state['url'] = route('videos.download', $video->id);
        }

        return $state;
    }
}
