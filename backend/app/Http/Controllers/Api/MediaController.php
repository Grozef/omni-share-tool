<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessMediaJob;
use App\Models\MediaFile;
use App\Models\Publication;
use App\Services\MediaProcessingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class MediaController extends Controller
{
    // Types acceptés (MIME détecté => extension), alignés sur les formats annoncés par MediaUploader
    private const ALLOWED_MIMES = [
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
        'image/gif'       => 'gif',
        'video/mp4'       => 'mp4',
        'video/quicktime' => 'mov',
        'video/webm'      => 'webm',
    ];

    public function __construct(private MediaProcessingService $mediaService) {}

    public function upload(Request $request): JsonResponse
    {
        // Un morceau isolé n'a pas de type reconnaissable : son type est contrôlé après assemblage
        $isChunk = $request->filled('total_chunks');

        $request->validate([
            'file'           => array_merge(
                ['required', 'file', 'max:2097152'], // 2GB max
                $isChunk ? [] : ['mimetypes:' . implode(',', array_keys(self::ALLOWED_MIMES))]
            ),
            'publication_id' => [
                'nullable',
                Rule::exists('publications', 'id')->where('user_id', $request->user()->id),
            ],
            'upload_id'      => 'nullable|uuid',
            'total_chunks'   => 'nullable|integer|min:1|max:10000',
            'chunk_index'    => 'nullable|required_with:total_chunks|integer|min:0|lt:total_chunks',
        ]);

        $file = $request->file('file');
        $mime = $file->getMimeType();
        $type = str_starts_with($mime, 'video/') ? 'video' : 'image';

        // Chunked upload support
        $chunkIndex = $request->input('chunk_index');
        $totalChunks = $request->input('total_chunks');
        $uploadId = $request->input('upload_id') ?? (string) Str::uuid();

        if ($totalChunks && $chunkIndex !== null) {
            return $this->handleChunkedUpload($request, $uploadId, (int) $chunkIndex, (int) $totalChunks, $type);
        }

        $path = $file->store('media/originals', 'public');

        $media = MediaFile::create([
            'user_id'        => $request->user()->id,
            'publication_id' => $request->input('publication_id'),
            'type'           => $type,
            'original_path'  => $path,
        ]);

        if ($type === 'video') {
            ProcessMediaJob::dispatch($media);
        }

        return response()->json($media->load([]), 201);
    }

    private function handleChunkedUpload(
        Request $request,
        string $uploadId,
        int $chunkIndex,
        int $totalChunks,
        string $type
    ): JsonResponse {
        // Morceaux rangés par utilisateur : un upload_id connu d'un autre ne permet ni d'y ajouter ni de le terminer
        $chunkDir = "media/chunks/{$request->user()->id}/{$uploadId}";
        Storage::put("{$chunkDir}/{$chunkIndex}", $request->file('file')->get());

        if ($chunkIndex + 1 < $totalChunks) {
            return response()->json(['upload_id' => $uploadId, 'chunk' => $chunkIndex, 'status' => 'partial']);
        }

        // All chunks received — assemble ($uploadId est un UUID validé : chemins sans traversée)
        $assembledPath = "{$chunkDir}/assembled";

        $out = fopen(Storage::path($assembledPath), 'wb');
        for ($i = 0; $i < $totalChunks; $i++) {
            fwrite($out, Storage::get("{$chunkDir}/{$i}"));
        }
        fclose($out);

        // Type détecté sur le fichier complet ; l'extension en découle, jamais celle du client
        $mime = Storage::mimeType($assembledPath);
        $ext = self::ALLOWED_MIMES[$mime] ?? null;

        if ($ext === null) {
            Storage::deleteDirectory($chunkDir);

            return response()->json(['error' => 'Unsupported media type'], 422);
        }

        $type = str_starts_with($mime, 'video/') ? 'video' : 'image';
        // nom tiré par le serveur : un upload_id réutilisé n'écrase plus l'original d'un autre
        $finalPath = 'media/originals/' . Str::uuid() . ".{$ext}";
        Storage::move($assembledPath, $finalPath);

        // Cleanup chunks
        Storage::deleteDirectory($chunkDir);

        $media = MediaFile::create([
            'user_id'        => $request->user()->id,
            'publication_id' => $request->input('publication_id'),
            'type'           => $type,
            'original_path'  => $finalPath,
        ]);

        if ($type === 'video') {
            ProcessMediaJob::dispatch($media);
        }

        return response()->json($media, 201);
    }

    public function convertToVideo(Request $request, int $id): JsonResponse
    {
        $media = MediaFile::ownedBy($request->user()->id)->findOrFail($id);

        $request->validate([
            'duration'    => 'nullable|integer|in:15,30,60',
            'platform'    => 'nullable|string',
            // pistes de media/audio/ seulement : les uploads (media/originals, media/chunks) restent hors d'atteinte
            'audio_path'  => ['nullable', 'string', 'regex:#^media/audio/[A-Za-z0-9_-]+\.(mp3|m4a|aac|wav|ogg)$#D'],
        ]);

        if (!$media->isImage()) {
            return response()->json(['error' => 'Media is not an image'], 422);
        }

        ProcessMediaJob::dispatch($media, [
            'convert_to_video' => true,
            'duration'         => $request->input('duration', 15),
            'platform'         => $request->input('platform', 'instagram'),
            'audio_path'       => $request->input('audio_path'),
        ]);

        return response()->json(['message' => 'Video conversion queued', 'media_id' => $media->id]);
    }

    public function preview(Request $request, int $id): JsonResponse
    {
        $media = MediaFile::ownedBy($request->user()->id)->findOrFail($id);

        return response()->json([
            'id'            => $media->id,
            'type'          => $media->type,
            'original_url'  => $media->original_url,
            'thumbnail_url' => $media->thumbnail_url,
            'processed_url' => $media->processed_path ? Storage::url($media->processed_path) : null,
            'width'         => $media->width,
            'height'        => $media->height,
            'duration'      => $media->duration,
        ]);
    }
}
