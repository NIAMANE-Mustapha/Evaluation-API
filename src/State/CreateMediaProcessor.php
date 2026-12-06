<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Media;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final readonly class CreateMediaProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private ProcessorInterface $innerProcessor,
        private RequestStack $requestStack,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        $request = $this->requestStack->getCurrentRequest();
        /** @var UploadedFile|null $uploadedFile */
        $uploadedFile = $request?->files->get('file');

        if (!$uploadedFile) {
            throw new BadRequestHttpException('Le fichier "file" est requis.');
        }

        if (!$uploadedFile->isValid()) {
            throw new BadRequestHttpException('Le fichier envoyé est invalide.');
        }

        $extension = strtolower($uploadedFile->guessExtension() ?? $uploadedFile->getClientOriginalExtension() ?? 'bin');
        if (in_array($extension, ['php', 'phtml', 'phar', 'exe', 'bat', 'sh'], true)) {
            throw new BadRequestHttpException('Type de fichier non autorisé.');
        }

        $targetDirectory = $this->projectDir . '/public/uploads/media';
        if (!is_dir($targetDirectory)) {
            mkdir($targetDirectory, 0777, true);
        }

        $filename = uniqid('media_', true) . '.' . $extension;
        $uploadedFile->move($targetDirectory, $filename);

        $media = new Media();
        $media->setChemin('/uploads/media/' . $filename);

        return $this->innerProcessor->process($media, $operation, $uriVariables, $context);
    }
}
