<?php

namespace App\Services\Face;

/**
 * STUB for a managed provider (for example AWS Rekognition). Not implemented: every call reports "unavailable",
 * so selecting it by mistake makes scans pending, never rejected.
 *
 * How to implement with AWS Rekognition (composer require aws/aws-sdk-php):
 *   embed():   Rekognition does not return raw vectors. Use IndexFaces into a private collection and store the
 *              returned FaceId as the "embedding" (e.g. ['face_id' => '...']), model_version = 'rekognition-<FaceModelVersion>'.
 *              face_count = count(FaceRecords) + count(UnindexedFaces); quality from FaceDetail.Quality (Sharpness/Brightness).
 *   compare(): SearchFacesByImage in the collection (or CompareFaces against the registration photo) and use
 *              Similarity / 100 as score. Map throttling / network errors to FaceServiceUnavailable.
 *   Region and data residency: check PDPA cross-border transfer rules before sending employee faces abroad.
 */
class ManagedFaceVerifier implements FaceVerifier
{
    public function embed(string $imagePath): FaceEmbeddingResult
    {
        throw new FaceServiceUnavailable('Managed face provider is not implemented.');
    }

    public function compare(array $storedEmbedding, string $imagePath): FaceMatchResult
    {
        throw new FaceServiceUnavailable('Managed face provider is not implemented.');
    }

    public function health(): array
    {
        return ['ok' => false, 'model_version' => null, 'message' => 'Managed provider is a stub (not implemented).'];
    }
}
