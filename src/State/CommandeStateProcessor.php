<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Post;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Boisson;
use App\Entity\Commande;
use App\Entity\User;
use App\Enum\StatutCommande;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final readonly class CommandeStateProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private ProcessorInterface $innerProcessor,
        private Security $security,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if ($data instanceof Commande) {
            $currentUser = $this->security->getUser();

            // Création d'une commande (POST)
            if ($operation instanceof Post) {
                $data->setCreatedAt(new \DateTimeImmutable());
                $data->setStatus(StatutCommande::EN_COURS_PREPARATION);

                if ($currentUser instanceof User) {
                    $data->setServeur($currentUser);
                }
            } else {
                // Modification d'une commande (PUT / PATCH)
                $previousData = $context['previous_data'] ?? null;

                if ($previousData instanceof Commande) {
                    // Règle : impossible de modifier une commande déjà payée
                    if ($previousData->getStatus() === StatutCommande::PAYEE) {
                        throw new BadRequestHttpException('Impossible de modifier une commande déjà payée.');
                    }

                    $isServeur = $this->security->isGranted('ROLE_SERVEUR');
                    $isBarman = $this->security->isGranted('ROLE_BARMAN');
                    $isPatron = $this->security->isGranted('ROLE_PATRON');

                    $previousBoissonIds = $previousData->getBoissons()->map(static fn (Boisson $b): ?int => $b->getId())->getValues();
                    $currentBoissonIds = $data->getBoissons()->map(static fn (Boisson $b): ?int => $b->getId())->getValues();
                    sort($previousBoissonIds);
                    sort($currentBoissonIds);

                    $boissonsChanged = $previousBoissonIds !== $currentBoissonIds;
                    $tableChanged = $data->getNumeroTable() !== $previousData->getNumeroTable();
                    $statusChanged = $data->getStatus() !== $previousData->getStatus();
                    $barmanChanged = $data->getBarman()?->getId() !== $previousData->getBarman()?->getId();

                    // Vérifications pour un Barman
                    if ($isBarman && !$isPatron && !$isServeur) {
                        if ($boissonsChanged) {
                            throw new AccessDeniedHttpException('Seul un serveur peut modifier les boissons d\'une commande.');
                        }

                        if ($tableChanged) {
                            throw new AccessDeniedHttpException('Seul un serveur peut modifier le numéro de table.');
                        }

                        if ($statusChanged && $data->getStatus() !== StatutCommande::PRETE) {
                            throw new AccessDeniedHttpException('Un barman peut uniquement passer une commande au statut prête.');
                        }

                        if ($barmanChanged) {
                            if (!$currentUser instanceof User || $data->getBarman()?->getId() !== $currentUser->getId()) {
                                throw new AccessDeniedHttpException('Un barman ne peut s\'attribuer une commande qu\'à lui-même.');
                            }
                        }
                    }

                    // Vérifications pour un Serveur
                    if ($isServeur && !$isPatron && !$isBarman) {
                        if ($statusChanged && $data->getStatus() !== StatutCommande::PAYEE) {
                            throw new AccessDeniedHttpException('Un serveur peut uniquement enregistrer le paiement d\'une commande.');
                        }

                        if ($barmanChanged) {
                            throw new AccessDeniedHttpException('Seul un barman peut s\'attribuer une commande.');
                        }
                    }
                }
            }
        }

        return $this->innerProcessor->process($data, $operation, $uriVariables, $context);
    }
}
