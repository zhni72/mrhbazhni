<?php

declare(strict_types=1);

namespace App\Tours\Http;

use App\Tours\Api\{ApiErrorCode, AuthoritativeTour, ProvisioningCommand, ToursApiException};
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class FileProvisioningIntentJournal
{
    public function __construct(private readonly HttpToursConfiguration $configuration) {}

    public function isAvailable(): bool
    {
        $dir = $this->configuration->intentDirectory;
        return $this->configuration->enabled && $dir !== '' && realpath($dir) === $dir && is_dir($dir) && is_writable($dir);
    }

    /** Serialize duplicate clicks; persist identity before IO. Existing intents are recovery-only. */
    public function withIntent(string $actor, AuthoritativeTour $tour, callable $observe): mixed
    {
        if (!$this->isAvailable() || $actor === '') throw new ToursApiException(ApiErrorCode::BACKEND_UNAVAILABLE);
        $key = hash('sha256', $actor."\0".$tour->data->id);
        $path = $this->configuration->intentDirectory.'/'.$key.'.json';
        if (is_link($path)) throw new ToursApiException(ApiErrorCode::BACKEND_UNAVAILABLE);
        $handle = @fopen($path, 'x+b');
        $created = is_resource($handle);
        if (!$created) $handle = @fopen($path, 'r+b');
        if (!is_resource($handle)) throw new ToursApiException(ApiErrorCode::BACKEND_UNAVAILABLE);
        try {
            $deadline = microtime(true) + 1;
            while (!flock($handle, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $deadline) throw new ToursApiException(ApiErrorCode::BACKEND_UNAVAILABLE);
                usleep(1000);
            }
            if ($created) {
                $command = ProvisioningCommand::plan($tour);
                $record = ['version' => 1, 'target' => hash('sha256', $this->configuration->baseUri),
                    'actor' => hash('sha256', $actor), 'operation_id' => $command->operationId,
                    'tour_id' => $command->tourId, 'expected_revision' => $command->expectedRevision];
                $data = json_encode($record, JSON_THROW_ON_ERROR);
                if (!@chmod($path, 0600) || fwrite($handle, $data) !== strlen($data) || !fflush($handle) || !fsync($handle)) throw new ToursApiException(ApiErrorCode::BACKEND_UNAVAILABLE);
                $directory = @fopen($this->configuration->intentDirectory, 'r');
                if (!is_resource($directory)) throw new ToursApiException(ApiErrorCode::BACKEND_UNAVAILABLE);
                try { if (!fsync($directory)) throw new ToursApiException(ApiErrorCode::BACKEND_UNAVAILABLE); }
                finally { fclose($directory); }
            } else {
                rewind($handle); $raw = stream_get_contents($handle, 2049);
                $record = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
                if (!is_array($record) || count($record) !== 6 || ($record['version'] ?? null) !== 1
                    || ($record['target'] ?? null) !== hash('sha256', $this->configuration->baseUri)
                    || ($record['actor'] ?? null) !== hash('sha256', $actor)
                    || ($record['tour_id'] ?? null) !== $tour->data->id
                    || !is_string($record['operation_id'] ?? null) || !is_string($record['expected_revision'] ?? null)) throw new ToursApiException(ApiErrorCode::BACKEND_UNAVAILABLE);
                $command = new ProvisioningCommand($record['operation_id'], $record['tour_id'], $record['expected_revision']);
            }
            return $observe($command, $created);
        } catch (ToursApiException $error) {
            throw new ToursApiException($error->reason);
        } catch (\Throwable) {
            // Empty/corrupt records fail closed; never replace an unknown identity.
            throw new ToursApiException(ApiErrorCode::BACKEND_UNAVAILABLE);
        } finally {
            flock($handle, LOCK_UN); fclose($handle);
        }
    }
}
