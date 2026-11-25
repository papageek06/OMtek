<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Intervention;
use App\Entity\OperationNotification;
use App\Entity\Site;
use App\Service\OperationNotificationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api')]
final class OperationNotificationController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly OperationNotificationService $notifications,
    ) {
    }

    #[Route('/admin/operation-notifications', methods: ['GET', 'PUT'])]
    #[IsGranted('ROLE_ADMIN')]
    public function settings(Request $request): JsonResponse
    {
        if ($request->isMethod('PUT')) {
            $data = $request->toArray();
            $recipient = $data['recipient'] ?? null;
            $cc = $data['cc'] ?? null;
            if (!is_string($recipient) || !is_array($cc) || !array_is_list($cc)) {
                return $this->json(['error' => 'Indiquez une adresse principale et une liste de copies.'], 400);
            }

            $recipient = trim($recipient);
            if ($recipient !== '' && !$this->isValidEmail($recipient)) {
                return $this->json(['error' => 'L’adresse principale est invalide.'], 400);
            }

            $copies = [];
            foreach ($cc as $address) {
                if (!is_string($address) || !$this->isValidEmail(trim($address))) {
                    return $this->json(['error' => 'Une adresse en copie est invalide.'], 400);
                }
                $address = trim($address);
                if (strcasecmp($address, $recipient) !== 0) {
                    $copies[strtolower($address)] = $address;
                }
            }
            $this->notifications->saveSettings($recipient, array_values($copies));
        }

        return $this->json($this->notifications->settings());
    }

    #[Route('/sites/{id<\d+>}/operation-notifications', methods: ['GET'])]
    public function siteDocuments(int $id): JsonResponse
    {
        $site = $this->em->find(Site::class, $id);
        if (!$site instanceof Site || !$this->canRead($site)) {
            throw $this->createNotFoundException();
        }

        return $this->json($this->listDocuments('site', $id));
    }

    #[Route('/interventions/{id<\d+>}/operation-notifications', methods: ['GET'])]
    public function interventionDocuments(int $id): JsonResponse
    {
        $intervention = $this->em->find(Intervention::class, $id);
        if (!$intervention instanceof Intervention || !$this->canRead($intervention->getSite(), $intervention)) {
            throw $this->createNotFoundException();
        }

        return $this->json($this->listDocuments('intervention', $id));
    }

    #[Route('/operation-notifications/{id<\d+>}/pdf', methods: ['GET'])]
    public function pdf(int $id): Response
    {
        $notice = $this->findDocument($id);
        $response = new Response($this->notifications->pdfContents($notice), headers: ['Content-Type' => 'application/pdf']);
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $this->notifications->filename($notice),
        ));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    #[Route('/admin/operation-notifications/{id<\d+>}/retry', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function retry(int $id): JsonResponse
    {
        $notice = $this->findDocument($id);
        $this->notifications->send($id);
        $this->em->refresh($notice);

        return $this->json([
            'id' => $notice->id,
            'type' => $notice->type,
            'createdAt' => $notice->createdAt->format(\DateTimeInterface::ATOM),
            'status' => $notice->status,
        ]);
    }

    private function findDocument(int $id): OperationNotification
    {
        $notice = $this->em->find(OperationNotification::class, $id);
        if (!$notice instanceof OperationNotification || !$this->canRead($notice->site, $notice->intervention)) {
            throw $this->createNotFoundException();
        }

        return $notice;
    }

    private function listDocuments(string $relation, int $id): array
    {
        $query = $this->em->createQueryBuilder()
            ->select('n.id, n.type, n.createdAt, n.status')
            ->from(OperationNotification::class, 'n')
            ->where('IDENTITY(n.' . $relation . ') = :id')
            ->setParameter('id', $id)
            ->orderBy('n.id', 'DESC');
        if (!$this->isGranted('ROLE_ADMIN')) {
            $query->join('n.site', 's')
                ->leftJoin('n.intervention', 'i')
                ->leftJoin('i.site', 'currentSite')
                ->andWhere('s.isHidden = false')
                ->andWhere('i.id IS NULL OR (i.archived = false AND currentSite.isHidden = false)');
        }

        return array_map(static function (array $row): array {
            $row['createdAt'] = $row['createdAt']->format(\DateTimeInterface::ATOM);

            return $row;
        }, $query->getQuery()->getArrayResult());
    }

    private function canRead(Site $site, ?Intervention $intervention = null): bool
    {
        return $this->isGranted('ROLE_ADMIN')
            || (!$site->isHidden() && ($intervention === null || (!$intervention->isArchived() && !$intervention->getSite()->isHidden())));
    }

    private function isValidEmail(string $address): bool
    {
        return strlen($address) <= 254 && filter_var($address, FILTER_VALIDATE_EMAIL) !== false;
    }
}
