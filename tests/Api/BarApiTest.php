<?php

namespace App\Tests\Api;

use App\DataFixtures\AppFixtures;
use Doctrine\Common\DataFixtures\Executor\ORMExecutor;
use Doctrine\Common\DataFixtures\Loader;
use Doctrine\Common\DataFixtures\Purger\ORMPurger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class BarApiTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;

    /** @var list<string> */
    private array $uploadedFilesToClean = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $container = static::getContainer();

        $this->entityManager = $container->get(EntityManagerInterface::class);
        $hasher = $container->get(UserPasswordHasherInterface::class);

        $loader = new Loader();
        $loader->addFixture(new AppFixtures($hasher));

        $executor = new ORMExecutor($this->entityManager, new ORMPurger($this->entityManager));
        $executor->execute($loader->getFixtures());
    }

    protected function tearDown(): void
    {
        foreach ($this->uploadedFilesToClean as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        parent::tearDown();
    }

    private function getJwtToken(string $username, string $password): string
    {
        $this->client->request(
            'POST',
            '/api/login_check',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['username' => $username, 'password' => $password], JSON_THROW_ON_ERROR),
        );

        $this->assertResponseIsSuccessful();
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return $data['token'];
    }

    private function requestWithToken(
        string $method,
        string $uri,
        ?string $token = null,
        ?array $body = null,
        string $contentType = 'application/ld+json',
    ): array {
        $headers = ['HTTP_ACCEPT' => 'application/ld+json'];
        if ($token !== null) {
            $headers['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        }
        if ($body !== null) {
            $headers['CONTENT_TYPE'] = $contentType;
        }

        $this->client->request(
            $method,
            $uri,
            server: $headers,
            content: $body !== null ? json_encode($body, JSON_THROW_ON_ERROR) : null,
        );

        $content = (string) $this->client->getResponse()->getContent();

        return $content !== '' ? (json_decode($content, true) ?? []) : [];
    }

    public function testClientPermissions(): void
    {
        // Documentation Swagger UI accessible
        $this->client->request('GET', '/api/docs', server: ['HTTP_ACCEPT' => 'text/html']);
        $this->assertResponseIsSuccessful();

        // Client (non authentifié) peut consulter la carte et le détail d'une boisson
        $boissons = $this->requestWithToken('GET', '/api/boissons');
        $this->assertResponseIsSuccessful();
        $this->assertCount(5, $boissons['member'] ?? $boissons['hydra:member'] ?? []);

        $firstBoissonId = ($boissons['member'] ?? $boissons['hydra:member'])[0]['id'];
        $this->requestWithToken('GET', '/api/boissons/' . $firstBoissonId);
        $this->assertResponseIsSuccessful();

        // Client bloqué sur les routes authentifiées
        $this->requestWithToken('GET', '/api/users');
        $this->assertResponseStatusCodeSame(401);

        $this->requestWithToken('GET', '/api/commandes');
        $this->assertResponseStatusCodeSame(401);

        $this->requestWithToken('POST', '/api/commandes', body: ['numeroTable' => 1, 'boissons' => []]);
        $this->assertResponseStatusCodeSame(401);

        $this->requestWithToken('POST', '/api/boissons', body: ['nom' => 'Test', 'prix' => '5.00']);
        $this->assertResponseStatusCodeSame(401);
    }

    public function testPatronUserManagementAndAccessControl(): void
    {
        $patronToken = $this->getJwtToken('patron', 'patron123');
        $barmanToken = $this->getJwtToken('barman', 'barman123');
        $serveurToken = $this->getJwtToken('mustapha-serveur', 'serveur123');

        // Patron liste les utilisateurs
        $users = $this->requestWithToken('GET', '/api/users', $patronToken);
        $this->assertResponseIsSuccessful();
        $members = $users['member'] ?? $users['hydra:member'];
        $this->assertCount(3, $members);

        $barmanId = null;
        foreach ($members as $u) {
            if ($u['username'] === 'barman') {
                $barmanId = $u['id'];
            }
        }
        $this->assertNotNull($barmanId);

        // Barman et serveur ne peuvent ni lister ni voir le détail ni créer/modifier/supprimer un user
        $this->requestWithToken('GET', '/api/users', $barmanToken);
        $this->assertResponseStatusCodeSame(403);

        $this->requestWithToken('GET', '/api/users/' . $barmanId, $barmanToken);
        $this->assertResponseStatusCodeSame(403);

        $this->requestWithToken('GET', '/api/users', $serveurToken);
        $this->assertResponseStatusCodeSame(403);

        $this->requestWithToken('POST', '/api/users', $barmanToken, [
            'username' => 'hack',
            'plainPassword' => '1234',
            'roles' => ['ROLE_SERVEUR'],
        ]);
        $this->assertResponseStatusCodeSame(403);

        // Validation : plainPassword obligatoire à la création (422, pas 500)
        $this->requestWithToken('POST', '/api/users', $patronToken, [
            'username' => 'sans-mdp',
            'roles' => ['ROLE_SERVEUR'],
        ]);
        $this->assertResponseStatusCodeSame(422);

        // Validation : rôle invalide refusé (422)
        $this->requestWithToken('POST', '/api/users', $patronToken, [
            'username' => 'role-invalide',
            'plainPassword' => 'secret123',
            'roles' => ['ROLE_INVALIDE'],
        ]);
        $this->assertResponseStatusCodeSame(422);

        // Patron crée un serveur
        $created = $this->requestWithToken('POST', '/api/users', $patronToken, [
            'username' => 'nouveau-serveur',
            'plainPassword' => 'secret123',
            'roles' => ['ROLE_SERVEUR'],
        ]);
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame('nouveau-serveur', $created['username']);
        $newUserId = $created['id'];

        // Le nouveau serveur peut se connecter avec son mot de passe hashé
        $newToken = $this->getJwtToken('nouveau-serveur', 'secret123');
        $this->assertNotEmpty($newToken);

        // Patron affiche le détail
        $detail = $this->requestWithToken('GET', '/api/users/' . $newUserId, $patronToken);
        $this->assertResponseIsSuccessful();
        $this->assertSame('nouveau-serveur', $detail['username']);

        // Patron modifie l'utilisateur
        $updated = $this->requestWithToken('PATCH', '/api/users/' . $newUserId, $patronToken, [
            'username' => 'serveur-modifie',
        ], 'application/merge-patch+json');
        $this->assertResponseIsSuccessful();
        $this->assertSame('serveur-modifie', $updated['username']);

        // Patron supprime l'utilisateur
        $this->requestWithToken('DELETE', '/api/users/' . $newUserId, $patronToken);
        $this->assertResponseStatusCodeSame(204);

        // Patron ne peut pas créer une boisson ou une commande
        $this->requestWithToken('POST', '/api/boissons', $patronToken, [
            'nom' => 'Eau',
            'prix' => '2.00',
        ]);
        $this->assertResponseStatusCodeSame(403);

        $this->requestWithToken('POST', '/api/commandes', $patronToken, [
            'numeroTable' => 1,
            'boissons' => [],
        ]);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testBarmanMediaAndBoissonCrud(): void
    {
        $barmanToken = $this->getJwtToken('barman', 'barman123');
        $serveurToken = $this->getJwtToken('mustapha-serveur', 'serveur123');

        // Création d'une fausse image PNG temporaire pour l'upload multipart
        $tmpFile = tempnam(sys_get_temp_dir(), 'img_') . '.png';
        // En-tête minimal PNG valide 1x1
        file_put_contents($tmpFile, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        $uploadedFile = new UploadedFile($tmpFile, 'cocktail.png', 'image/png', null, true);

        // Un serveur ne peut pas uploader un média
        $this->client->request(
            'POST',
            '/api/media',
            files: ['file' => $uploadedFile],
            server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $serveurToken],
        );
        $this->assertResponseStatusCodeSame(403);

        // Le barman upload un média
        $tmpFile2 = tempnam(sys_get_temp_dir(), 'img_') . '.png';
        file_put_contents($tmpFile2, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        $uploadedFile2 = new UploadedFile($tmpFile2, 'cocktail.png', 'image/png', null, true);

        $this->client->request(
            'POST',
            '/api/media',
            files: ['file' => $uploadedFile2],
            server: [
                'HTTP_AUTHORIZATION' => 'Bearer ' . $barmanToken,
                'HTTP_ACCEPT' => 'application/ld+json',
            ],
        );
        $this->assertResponseStatusCodeSame(201);
        $media = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertStringStartsWith('/uploads/media/', $media['chemin']);

        $projectDir = static::getContainer()->getParameter('kernel.project_dir');
        $savedPath = $projectDir . '/public' . $media['chemin'];
        $this->assertFileExists($savedPath);
        $this->uploadedFilesToClean[] = $savedPath;
        @unlink($tmpFile);

        // Le barman crée une boisson avec ce média
        $boisson = $this->requestWithToken('POST', '/api/boissons', $barmanToken, [
            'nom' => 'Spritz',
            'prix' => '8.00',
            'photo' => '/api/media/' . $media['id'],
        ]);
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame('Spritz', $boisson['nom']);

        // Réutiliser le même média OneToOne renvoie une erreur 422 propre (pas 500)
        $this->requestWithToken('POST', '/api/boissons', $barmanToken, [
            'nom' => 'Spritz 2',
            'prix' => '8.50',
            'photo' => '/api/media/' . $media['id'],
        ]);
        $this->assertResponseStatusCodeSame(422);

        // Le serveur ne peut pas créer/modifier/supprimer une boisson
        $this->requestWithToken('POST', '/api/boissons', $serveurToken, [
            'nom' => 'Eau',
            'prix' => '1.00',
        ]);
        $this->assertResponseStatusCodeSame(403);

        $this->requestWithToken('PATCH', '/api/boissons/' . $boisson['id'], $serveurToken, [
            'prix' => '9.00',
        ], 'application/merge-patch+json');
        $this->assertResponseStatusCodeSame(403);

        $this->requestWithToken('DELETE', '/api/boissons/' . $boisson['id'], $serveurToken);
        $this->assertResponseStatusCodeSame(403);

        // Le barman modifie et supprime la boisson
        $updated = $this->requestWithToken('PATCH', '/api/boissons/' . $boisson['id'], $barmanToken, [
            'prix' => '9.50',
        ], 'application/merge-patch+json');
        $this->assertResponseIsSuccessful();
        $this->assertSame('9.50', $updated['prix']);

        $this->requestWithToken('DELETE', '/api/boissons/' . $boisson['id'], $barmanToken);
        $this->assertResponseStatusCodeSame(204);
    }

    public function testCommandeWorkflowAndRoleIsolation(): void
    {
        $patronToken = $this->getJwtToken('patron', 'patron123');
        $barmanToken = $this->getJwtToken('barman', 'barman123');
        $serveurToken = $this->getJwtToken('mustapha-serveur', 'serveur123');

        // Récupérer les boissons et le barman id
        $boissonsResp = $this->requestWithToken('GET', '/api/boissons');
        $boissons = $boissonsResp['member'] ?? $boissonsResp['hydra:member'];
        $b1 = '/api/boissons/' . $boissons[0]['id'];
        $b2 = '/api/boissons/' . $boissons[1]['id'];
        $b3 = '/api/boissons/' . $boissons[2]['id'];

        $usersResp = $this->requestWithToken('GET', '/api/users', $patronToken);
        $users = $usersResp['member'] ?? $usersResp['hydra:member'];
        $barmanId = null;
        $patronId = null;
        foreach ($users as $u) {
            if ($u['username'] === 'barman') {
                $barmanId = $u['id'];
            }
            if ($u['username'] === 'patron') {
                $patronId = $u['id'];
            }
        }

        // Barman ne peut pas créer une commande (route du serveur)
        $this->requestWithToken('POST', '/api/commandes', $barmanToken, [
            'numeroTable' => 10,
            'boissons' => [$b1],
        ]);
        $this->assertResponseStatusCodeSame(403);

        // Serveur crée une commande : date/heure auto, statut auto, serveur auto-attribué
        $commande = $this->requestWithToken('POST', '/api/commandes', $serveurToken, [
            'numeroTable' => 12,
            'boissons' => [$b1, $b2],
        ]);
        $this->assertResponseStatusCodeSame(201);
        $this->assertNotEmpty($commande['createdAt']);
        $this->assertSame('en cours de préparation', $commande['status']);
        $this->assertSame('mustapha-serveur', $commande['serveur']['username']);
        $commandeId = $commande['id'];

        // Serveur ne peut pas s'attribuer barman ni passer à prête
        $this->requestWithToken('PATCH', '/api/commandes/' . $commandeId, $serveurToken, [
            'status' => 'prête',
        ], 'application/merge-patch+json');
        $this->assertResponseStatusCodeSame(403);

        $this->requestWithToken('PATCH', '/api/commandes/' . $commandeId, $serveurToken, [
            'barman' => '/api/users/' . $barmanId,
        ], 'application/merge-patch+json');
        $this->assertResponseStatusCodeSame(403);

        // Barman liste les commandes en cours
        $enCours = $this->requestWithToken('GET', '/api/commandes?status=' . urlencode('en cours de préparation'), $barmanToken);
        $this->assertResponseIsSuccessful();
        $enCoursIds = array_column($enCours['member'] ?? $enCours['hydra:member'], 'id');
        $this->assertContains($commandeId, $enCoursIds);

        // Barman ne peut pas modifier les boissons, la table, ou payer
        $this->requestWithToken('PATCH', '/api/commandes/' . $commandeId, $barmanToken, [
            'boissons' => [$b3],
        ], 'application/merge-patch+json');
        $this->assertResponseStatusCodeSame(403);

        $this->requestWithToken('PATCH', '/api/commandes/' . $commandeId, $barmanToken, [
            'numeroTable' => 99,
        ], 'application/merge-patch+json');
        $this->assertResponseStatusCodeSame(403);

        $this->requestWithToken('PATCH', '/api/commandes/' . $commandeId, $barmanToken, [
            'status' => 'payée',
        ], 'application/merge-patch+json');
        $this->assertResponseStatusCodeSame(403);

        // Barman ne peut pas attribuer la commande à quelqu'un d'autre
        $this->requestWithToken('PATCH', '/api/commandes/' . $commandeId, $barmanToken, [
            'barman' => '/api/users/' . $patronId,
        ], 'application/merge-patch+json');
        $this->assertResponseStatusCodeSame(403);

        // Barman s'attribue la commande et la passe à prête
        $assigned = $this->requestWithToken('PATCH', '/api/commandes/' . $commandeId, $barmanToken, [
            'barman' => '/api/users/' . $barmanId,
            'status' => 'prête',
        ], 'application/merge-patch+json');
        $this->assertResponseIsSuccessful();
        $this->assertSame('prête', $assigned['status']);
        $this->assertSame('barman', $assigned['barman']['username']);

        // Serveur met à jour les boissons d'une commande non payée
        $updatedDrinks = $this->requestWithToken('PATCH', '/api/commandes/' . $commandeId, $serveurToken, [
            'boissons' => [$b1, $b3],
        ], 'application/merge-patch+json');
        $this->assertResponseIsSuccessful();
        $this->assertCount(2, $updatedDrinks['boissons']);

        // Serveur enregistre le paiement
        $paid = $this->requestWithToken('PATCH', '/api/commandes/' . $commandeId, $serveurToken, [
            'status' => 'payée',
        ], 'application/merge-patch+json');
        $this->assertResponseIsSuccessful();
        $this->assertSame('payée', $paid['status']);

        // Impossible de modifier une commande déjà payée
        $this->requestWithToken('PATCH', '/api/commandes/' . $commandeId, $serveurToken, [
            'boissons' => [$b2],
        ], 'application/merge-patch+json');
        $this->assertResponseStatusCodeSame(400);

        // Filtre par période accessible pour patron, barman et serveur
        $after = (new \DateTimeImmutable('-1 day'))->format('Y-m-d');
        $before = (new \DateTimeImmutable('+1 day'))->format('Y-m-d');
        $filterUrl = sprintf('/api/commandes?createdAt[after]=%s&createdAt[before]=%s', $after, $before);

        foreach ([$patronToken, $barmanToken, $serveurToken] as $token) {
            $filtered = $this->requestWithToken('GET', $filterUrl, $token);
            $this->assertResponseIsSuccessful();
            $this->assertGreaterThanOrEqual(1, count($filtered['member'] ?? $filtered['hydra:member']));
        }
    }
}
