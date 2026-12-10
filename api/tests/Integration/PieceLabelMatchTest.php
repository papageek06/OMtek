<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\Piece;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PieceLabelMatchTest extends WebTestCase
{
    public function testTechnicianMatchesExactReferencesAndAliasesFromLabel(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertSame('pdo_sqlite', $em->getConnection()->getParams()['driver']);
        $tool = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        $em->persist((new User())
            ->setEmail('label-tech@example.test')
            ->setPassword('unused')
            ->setFirstName('Test')
            ->setLastName('Label')
            ->setRoles([User::ROLE_TECH])
            ->setApiToken('label-tech-token')
            ->setApiTokenExpiresAt(new \DateTimeImmutable('+1 day')));

        $part = (new Piece())->setReference('D0BM-2216')->setRefBis('734646741064')->setLibelle('Pièce Ricoh');
        $alias = (new Piece())->setReference('D0BM-2216-KIT')->setRefBis('D0BM 2216')->setLibelle('Kit Ricoh');
        $prefix = (new Piece())->setReference('D0BM-22160')->setLibelle('Autre référence');
        foreach ([$part, $alias, $prefix] as $piece) {
            $em->persist($piece);
        }
        $em->flush();

        $route = '/api/pieces/label-matches';
        $auth = ['HTTP_AUTHORIZATION' => 'Bearer label-tech-token'];

        $client->jsonRequest('POST', $route, ['candidates' => ['d0bm2216']]);
        self::assertResponseStatusCodeSame(401);

        $client->jsonRequest('POST', $route, ['candidates' => ['d0bm — 2216', '734646741064', 'd0bm']], $auth);
        self::assertResponseIsSuccessful();
        self::assertSame([
            ['id' => $part->getId(), 'reference' => 'D0BM-2216', 'refBis' => '734646741064', 'libelle' => 'Pièce Ricoh'],
            ['id' => $alias->getId(), 'reference' => 'D0BM-2216-KIT', 'refBis' => 'D0BM 2216', 'libelle' => 'Kit Ricoh'],
        ], json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR));

        $client->jsonRequest('POST', $route, ['candidates' => ['2216', '73464674106']], $auth);
        self::assertResponseIsSuccessful();
        self::assertSame('[]', $client->getResponse()->getContent());

        $client->jsonRequest('POST', $route, ['candidates' => array_fill(0, 101, 'D0BM2216')], $auth);
        self::assertResponseStatusCodeSame(400);

        $client->jsonRequest('POST', $route, ['candidates' => [123]], $auth);
        self::assertResponseStatusCodeSame(400);
    }
}
