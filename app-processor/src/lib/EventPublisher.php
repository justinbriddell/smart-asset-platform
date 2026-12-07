<?php
declare(strict_types=1);

/**
 * Announces "a new object is ready" WITHOUT waiting for any processing.
 *
 * - gcp:   nothing to do here. The bucket has a Pub/Sub notification
 *          (OBJECT_FINALIZE), so GCS itself publishes the event the
 *          moment the upload completes.
 * - local: we publish the same message shape (GCS notification format)
 *          to the Pub/Sub emulator, which pushes it to the ai-worker.
 *
 * Either way the web request returns immediately: zero synchronous
 * blocking on the AI pipeline.
 */
final class EventPublisher
{
    public static function objectFinalized(string $objectPath, string $mime, int $size): void
    {
        if (Config::isGcp()) {
            return; // GCS -> Pub/Sub notification handles it
        }

        $host = Config::get('PUBSUB_EMULATOR_HOST', 'pubsub-emulator:8085');
        $project = Config::get('GCP_PROJECT', 'local-project');
        $topic = Config::get('PUBSUB_TOPIC', 'asset-uploads');

        $data = json_encode([
            'kind' => 'storage#object',
            'bucket' => 'local',
            'name' => $objectPath,
            'contentType' => $mime,
            'size' => (string) $size,
        ]);
        $body = json_encode(['messages' => [[
            'data' => base64_encode((string) $data),
            'attributes' => [
                'eventType' => 'OBJECT_FINALIZE',
                'bucketId' => 'local',
                'objectId' => $objectPath,
                'payloadFormat' => 'JSON_API_V1',
            ],
        ]]]);

        $ch = curl_init("http://{$host}/v1/projects/{$project}/topics/{$topic}:publish");
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($resp === false || $code >= 300) {
            throw new RuntimeException("Pub/Sub emulator publish failed (HTTP {$code})");
        }
    }
}
