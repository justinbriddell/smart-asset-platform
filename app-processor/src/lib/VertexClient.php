<?php
declare(strict_types=1);

use Google\Auth\ApplicationDefaultCredentials;

/**
 * Query-time embeddings for semantic search (the heavy per-asset AI work
 * happens asynchronously in the ai-worker). Uses Application Default
 * Credentials: the Cloud Run service account in production, your
 * gcloud ADC login locally. No API keys.
 */
final class VertexClient
{
    private const SCOPE = 'https://www.googleapis.com/auth/cloud-platform';

    /** 768-d query vector in the same space as assets.text_embedding */
    public static function embedQueryText(string $text): ?array
    {
        $model = Config::get('TEXT_EMBED_MODEL', 'gemini-embedding-001');
        $resp = self::predict($model, [
            'instances' => [['content' => $text, 'task_type' => 'RETRIEVAL_QUERY']],
            'parameters' => ['outputDimensionality' => 768],
        ]);
        return $resp['predictions'][0]['embeddings']['values'] ?? null;
    }

    /** 1408-d multimodal vector for TEXT (cross-modal: text -> images) */
    public static function embedMultimodalText(string $text): ?array
    {
        $resp = self::predict(Config::get('MM_EMBED_MODEL', 'multimodalembedding@001'), [
            'instances' => [['text' => mb_substr($text, 0, 900)]],
            'parameters' => ['dimension' => 1408],
        ]);
        return $resp['predictions'][0]['textEmbedding'] ?? null;
    }

    /** 1408-d multimodal vector for an IMAGE (cross-modal: image -> anything) */
    public static function embedImage(string $bytes): ?array
    {
        $resp = self::predict(Config::get('MM_EMBED_MODEL', 'multimodalembedding@001'), [
            'instances' => [['image' => ['bytesBase64Encoded' => base64_encode($bytes)]]],
            'parameters' => ['dimension' => 1408],
        ]);
        return $resp['predictions'][0]['imageEmbedding'] ?? null;
    }

    private static function predict(string $model, array $payload): array
    {
        $project = Config::get('GCP_PROJECT');
        $loc = Config::get('EMBED_LOCATION', 'us-central1');
        if ($project === null) {
            throw new RuntimeException('GCP_PROJECT is not configured');
        }
        $url = "https://{$loc}-aiplatform.googleapis.com/v1/projects/{$project}/locations/{$loc}"
             . "/publishers/google/models/{$model}:predict";

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . self::token(),
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
        ]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false || $code !== 200) {
            throw new RuntimeException("Vertex AI predict failed (HTTP {$code})");
        }
        return json_decode((string) $body, true) ?? [];
    }

    private static function token(): string
    {
        $creds = ApplicationDefaultCredentials::getCredentials([self::SCOPE]);
        $tok = $creds->fetchAuthToken();
        if (empty($tok['access_token'])) {
            throw new RuntimeException('Could not obtain Google access token');
        }
        return $tok['access_token'];
    }
}
