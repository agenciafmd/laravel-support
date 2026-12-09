<?php

declare(strict_types=1);

namespace Agenciafmd\Support\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Storage;
use ProtoneMedia\LaravelFFMpeg\Exceptions\MediaException;
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

/**
 * Converte o vídeo enviado para H.264/AAC, no tamanho exato informado, no disco em que ele foi salvo.
 * Amplia o vídeo até o menor lado atingir o alvo e corta o excedente do maior lado, centralizado,
 * como o `ImageUploadWithAutomaticallyResize` faz com as imagens. Com `mute`, remove a trilha de áudio. Arquivos que não são vídeo são ignorados,
 * e o vídeo fica como foi enviado quando o servidor não tem o ffmpeg/ffprobe ou tem uma versão anterior à 9.
 */
#[FailOnTimeout]
#[Timeout(600)]
#[Tries(1)]
final class OptimizeVideo implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $disk,
        public string $path,
        public int $width = 1440,
        public int $height = 810,
        public bool $mute = true,
    ) {
        $this->onQueue('low');
    }

    public function handle(): void
    {
        $disk = Storage::disk($this->disk);

        if (! $disk->exists($this->path) || ! str((string) $disk->mimeType($this->path))->startsWith('video/')) {
            return;
        }

        /* o libx264 só aceita dimensões pares */
        $width = $this->width - ($this->width % 2);
        $height = $this->height - ($this->height % 2);

        $temporaryPath = str($this->path)
            ->beforeLast('.')
            ->append('.optimizing.mp4')
            ->toString();

        $export = FFMpeg::disk($this->disk)
            ->open($this->path)
            ->export()
            ->cover($width, $height)
            ->video('libx264', crf: 28, preset: 'medium')
            ->outputOptions(['-movflags', '+faststart']);

        if ($this->mute) {
            $export->withoutAudio();
        } else {
            $export->audio('aac');
        }

        try {
            $export->save($temporaryPath);

            $stream = $disk->readStream($temporaryPath);

            if (is_resource($stream)) {
                $disk->writeStream($this->path, $stream, ['visibility' => $disk->getVisibility($this->path)]);
            }
        } catch (MediaException $mediaException) {
            if (! in_array($mediaException->category, ['launch', 'version'], true)) {
                throw $mediaException;
            }

            logger()->warning('Video not optimized: ffmpeg/ffprobe not found on the server or older than 9.0.', [
                'disk' => $this->disk,
                'path' => $this->path,
                'exception' => $mediaException->getMessage(),
            ]);
        } finally {
            $disk->delete($temporaryPath);
        }
    }
}
