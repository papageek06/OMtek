<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Site;
use App\Entity\SiteWriteReceipt;
use App\Entity\User;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class SiteWriteService
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * @param callable(): JsonResponse $write
     * @param callable(int): JsonResponse $replay
     */
    public function execute(
        Site $site,
        User $actor,
        Request $request,
        string $operation,
        callable $write,
        callable $replay,
    ): JsonResponse {
        $key = $request->headers->get('Idempotency-Key');
        if ($key !== null && !preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i', $key)) {
            return new JsonResponse(['error' => 'Idempotency-Key doit etre un UUID'], Response::HTTP_BAD_REQUEST);
        }

        $connection = $this->em->getConnection();

        return $connection->transactional(function () use ($site, $actor, $request, $operation, $write, $replay, $key): JsonResponse {
            $this->em->lock($site, LockMode::PESSIMISTIC_WRITE);
            if ($key === null) {
                return $write();
            }

            $receipt = $this->em->find(SiteWriteReceipt::class, [
                'site' => $site,
                'actor' => $actor,
                'operation' => $operation,
                'requestKey' => strtolower($key),
            ]);
            $hash = hash('sha256', $request->getContent());
            if ($receipt !== null) {
                if ($receipt->requestHash !== $hash) {
                    return new JsonResponse(['error' => 'Cette operation a deja ete enregistree avec une autre saisie'], Response::HTTP_CONFLICT);
                }

                return $replay($receipt->resourceId);
            }

            $response = $write();
            if ($response->getStatusCode() === Response::HTTP_CREATED) {
                $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
                $this->em->persist(new SiteWriteReceipt(
                    $site,
                    $actor,
                    $operation,
                    strtolower($key),
                    $hash,
                    $body['id'] ?? $body['movement']['id'],
                ));
                $this->em->flush();
            }

            return $response;
        });
    }
}
