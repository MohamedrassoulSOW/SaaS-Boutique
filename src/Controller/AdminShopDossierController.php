<?php

namespace App\Controller;

use App\Entity\ActivityLog;
use App\Entity\CashSession;
use App\Entity\Category;
use App\Entity\Customer;
use App\Entity\CustomerPayment;
use App\Entity\Expense;
use App\Entity\Inventory;
use App\Entity\InventoryItem;
use App\Entity\Invoice;
use App\Entity\Payment;
use App\Entity\Product;
use App\Entity\PurchaseOrder;
use App\Entity\PurchaseOrderItem;
use App\Entity\Sale;
use App\Entity\SaleItem;
use App\Entity\Shop;
use App\Entity\ShopContract;
use App\Entity\ShopMember;
use App\Entity\StockMovement;
use App\Entity\Subscription;
use App\Entity\Supplier;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/shops')]
#[IsGranted('ROLE_ADMIN')]
class AdminShopDossierController extends AbstractController
{
    private const PER_PAGE = 40;

    /** @var array<string, string> */
    private const TABS = [
        'fiche' => 'Identité',
        'catalogue' => 'Catalogue',
        'ventes' => 'Ventes',
        'stock' => 'Stock et achats',
        'clients' => 'Clients',
        'finance' => 'Caisse et dépenses',
        'equipe' => 'Équipe',
        'journal' => 'Journal',
    ];

    public function __construct(private EntityManagerInterface $em)
    {
    }

    #[Route('/{id}', name: 'admin_shop_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(Shop $shop, Request $request): Response
    {
        $onglet = (string) $request->query->get('onglet', 'fiche');
        if (!isset(self::TABS[$onglet])) {
            $onglet = 'fiche';
        }

        $q = $this->searchTerm($request);
        $data = ['summary' => $this->summary($shop)];

        $data = match ($onglet) {
            'fiche' => $data + $this->fiche($shop),
            'catalogue' => $data + ['categories' => $this->categories($shop), 'suppliers' => $this->suppliers($shop), 'products' => $this->products($shop, $request, $q)],
            'ventes' => $data + ['sales' => $this->sales($shop, $request, $q)],
            'stock' => $data + [
                'movements' => $this->movements($shop, $request),
                'purchases' => $this->purchases($shop, $request),
                'purchaseItems' => [],
                'inventories' => $this->inventories($shop),
            ],
            'clients' => $data + ['customers' => $this->customers($shop, $request, $q), 'payments' => $this->customerPayments($shop, $request)],
            'finance' => $data + ['expenses' => $this->expenses($shop, $request), 'sessions' => $this->cashSessions($shop, $request)],
            'equipe' => $data + ['members' => $this->members($shop)],
            'journal' => $data + ['logs' => $this->logs($shop, $request, $q)],
            default => $data,
        };

        if ($onglet === 'stock') {
            $data['purchaseItems'] = $this->purchaseItems($data['purchases']['rows']);
        }

        return $this->render('admin/shop_dossier.html.twig', $data + [
            'shop' => $shop,
            'onglet' => $onglet,
            'tabs' => self::TABS,
            'q' => $q,
            'labels' => $this->labels(),
        ]);
    }

    #[Route('/{id}/ventes/{saleId}', name: 'admin_shop_sale', requirements: ['id' => '\d+', 'saleId' => '\d+'], methods: ['GET'])]
    public function sale(Shop $shop, int $saleId): Response
    {
        $sale = $this->em->createQueryBuilder()
            ->select('s', 'c', 'u')
            ->from(Sale::class, 's')
            ->leftJoin('s.customer', 'c')
            ->leftJoin('s.soldBy', 'u')
            ->andWhere('s.id = :id')
            ->andWhere('s.shop = :shop')
            ->setParameter('id', $saleId)
            ->setParameter('shop', $shop)
            ->getQuery()
            ->getOneOrNullResult();

        if (!$sale instanceof Sale) {
            throw $this->createNotFoundException('Vente introuvable pour cette boutique.');
        }

        $lines = $this->em->createQueryBuilder()
            ->select('i.quantity AS quantity, i.unitPrice AS unitPrice, i.unitCost AS unitCost, p.id AS productId, p.name AS productName, p.reference AS productReference, p.photoMime AS photoMime')
            ->from(SaleItem::class, 'i')
            ->join('i.product', 'p')
            ->andWhere('i.sale = :sale')
            ->setParameter('sale', $sale)
            ->getQuery()
            ->getArrayResult();

        $invoice = $this->em->createQueryBuilder()
            ->select('i.number AS number')
            ->from(Invoice::class, 'i')
            ->andWhere('i.sale = :sale')
            ->setParameter('sale', $sale)
            ->getQuery()
            ->getOneOrNullResult();

        return $this->render('admin/shop_sale.html.twig', [
            'shop' => $shop,
            'sale' => $sale,
            'lines' => $lines,
            'invoiceNumber' => \is_array($invoice) ? ($invoice['number'] ?? null) : null,
            'onglet' => 'ventes',
            'tabs' => self::TABS,
            'labels' => $this->labels(),
            'summary' => $this->summary($shop),
        ]);
    }

    #[Route('/{id}/inventaires/{inventoryId}', name: 'admin_shop_inventory', requirements: ['id' => '\d+', 'inventoryId' => '\d+'], methods: ['GET'])]
    public function inventory(Shop $shop, int $inventoryId): Response
    {
        $inventory = $this->em->getRepository(Inventory::class)->findOneBy([
            'id' => $inventoryId,
            'shop' => $shop,
        ]);
        if (!$inventory instanceof Inventory) {
            throw $this->createNotFoundException('Inventaire introuvable pour cette boutique.');
        }

        $lines = $this->em->createQueryBuilder()
            ->select('i.theoreticalQty AS theoreticalQty, i.realQty AS realQty, p.id AS productId, p.name AS productName, p.reference AS productReference')
            ->from(InventoryItem::class, 'i')
            ->join('i.product', 'p')
            ->andWhere('i.inventory = :inventory')
            ->setParameter('inventory', $inventory)
            ->orderBy('p.name', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return $this->render('admin/shop_inventory.html.twig', [
            'shop' => $shop,
            'inventory' => $inventory,
            'lines' => $lines,
            'onglet' => 'stock',
            'tabs' => self::TABS,
            'labels' => $this->labels(),
            'summary' => $this->summary($shop),
        ]);
    }

    #[Route('/{id}/produits/{productId}/photo', name: 'admin_shop_product_photo', requirements: ['id' => '\d+', 'productId' => '\d+'], methods: ['GET'])]
    public function productPhoto(Shop $shop, int $productId): Response
    {
        $product = $this->em->getRepository(Product::class)->find($productId);
        if (!$product instanceof Product || $product->getShop()?->getId() !== $shop->getId()) {
            throw $this->createNotFoundException();
        }

        $data = $product->getPhotoData();
        if ($data === null) {
            throw $this->createNotFoundException();
        }

        $response = new Response($data, 200, [
            'Content-Type' => $product->getPhotoMime() ?: 'application/octet-stream',
            'Cache-Control' => 'private, max-age=3600',
        ]);
        $response->headers->set(
            'Content-Disposition',
            HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $product->getPhotoName() ?: 'photo.jpg')
        );

        return $response;
    }

    /** @return array<string, int|float|string> */
    private function summary(Shop $shop): array
    {
        $count = function (string $class, string $alias) use ($shop): int {
            return (int) $this->em->createQueryBuilder()
                ->select(sprintf('COUNT(%s.id)', $alias))
                ->from($class, $alias)
                ->andWhere(sprintf('%s.shop = :shop', $alias))
                ->setParameter('shop', $shop)
                ->getQuery()
                ->getSingleScalarResult();
        };

        $monthStart = new \DateTimeImmutable('first day of this month midnight');

        return [
            'products' => $count(Product::class, 'p'),
            'lowStock' => (int) $this->em->createQueryBuilder()
                ->select('COUNT(p.id)')
                ->from(Product::class, 'p')
                ->andWhere('p.shop = :shop')
                ->andWhere('p.isActive = true')
                ->andWhere('p.quantity <= p.minStock')
                ->setParameter('shop', $shop)
                ->getQuery()
                ->getSingleScalarResult(),
            'customers' => $count(Customer::class, 'c'),
            'debt' => (string) $this->em->createQueryBuilder()
                ->select('COALESCE(SUM(c.balance), 0)')
                ->from(Customer::class, 'c')
                ->andWhere('c.shop = :shop')
                ->andWhere('c.balance > 0')
                ->setParameter('shop', $shop)
                ->getQuery()
                ->getSingleScalarResult(),
            'sales' => (int) $this->em->createQueryBuilder()
                ->select('COUNT(s.id)')
                ->from(Sale::class, 's')
                ->andWhere('s.shop = :shop')
                ->andWhere('s.status = :status')
                ->setParameter('shop', $shop)
                ->setParameter('status', Sale::STATUS_COMPLETED)
                ->getQuery()
                ->getSingleScalarResult(),
            'lifetimeGross' => (string) $this->em->createQueryBuilder()
                ->select('COALESCE(SUM(s.total), 0)')
                ->from(Sale::class, 's')
                ->andWhere('s.shop = :shop')
                ->andWhere('s.status = :status')
                ->setParameter('shop', $shop)
                ->setParameter('status', Sale::STATUS_COMPLETED)
                ->getQuery()
                ->getSingleScalarResult(),
            'monthGross' => (string) $this->em->createQueryBuilder()
                ->select('COALESCE(SUM(s.total), 0)')
                ->from(Sale::class, 's')
                ->andWhere('s.shop = :shop')
                ->andWhere('s.status = :status')
                ->andWhere('s.soldAt >= :from')
                ->setParameter('shop', $shop)
                ->setParameter('status', Sale::STATUS_COMPLETED)
                ->setParameter('from', $monthStart)
                ->getQuery()
                ->getSingleScalarResult(),
            'stockValue' => (string) $this->em->createQueryBuilder()
                ->select('COALESCE(SUM(p.purchasePrice * p.quantity), 0)')
                ->from(Product::class, 'p')
                ->andWhere('p.shop = :shop')
                ->andWhere('p.isActive = true')
                ->setParameter('shop', $shop)
                ->getQuery()
                ->getSingleScalarResult(),
        ];
    }

    /** @return array{contract: ?array<string, mixed>, subscription: ?Subscription, subPayments: list<Payment>} */
    private function fiche(Shop $shop): array
    {
        $contract = $this->em->createQueryBuilder()
            ->select(
                'c.id AS id',
                'c.number AS number',
                'c.status AS status',
                'c.plan AS plan',
                'c.price AS price',
                'c.billingPeriod AS billingPeriod',
                'c.startsAt AS startsAt',
                'c.endsAt AS endsAt',
                'c.termsVersion AS termsVersion',
                'c.platformSignedBy AS platformSignedBy',
                'c.platformSignedAt AS platformSignedAt',
                'c.merchantSignedBy AS merchantSignedBy',
                'c.merchantSignedTitle AS merchantSignedTitle',
                'c.merchantSignedAt AS merchantSignedAt',
                'c.discussionNotes AS discussionNotes',
                'c.createdAt AS createdAt',
            )
            ->from(ShopContract::class, 'c')
            ->andWhere('c.shop = :shop')
            ->setParameter('shop', $shop)
            ->getQuery()
            ->getOneOrNullResult();

        if (\is_array($contract)) {
            $contract['planLabel'] = Subscription::planLabel((string) $contract['plan']);
            $contract['billingLabel'] = $contract['billingPeriod'] === ShopContract::BILLING_ANNUAL ? 'Annuel' : 'Mensuel';
            $contract['statusLabel'] = match ($contract['status']) {
                ShopContract::STATUS_SIGNED => 'Signé',
                ShopContract::STATUS_TERMINATED => 'Résilié',
                ShopContract::STATUS_DRAFT => 'Brouillon',
                default => 'En attente de signature',
            };
        }

        $subscription = $shop->getMerchant()?->getSubscription();
        $subPayments = [];
        if ($subscription instanceof Subscription) {
            $subPayments = $this->em->getRepository(Payment::class)->findBy(
                ['subscription' => $subscription],
                ['createdAt' => 'DESC']
            );
        }

        return [
            'contract' => \is_array($contract) ? $contract : null,
            'subscription' => $subscription,
            'subPayments' => $subPayments,
        ];
    }

    /** @return list<Category> */
    private function categories(Shop $shop): array
    {
        return $this->em->getRepository(Category::class)->findBy(['shop' => $shop], ['name' => 'ASC']);
    }

    /** @return list<Supplier> */
    private function suppliers(Shop $shop): array
    {
        return $this->em->getRepository(Supplier::class)->findBy(['shop' => $shop], ['name' => 'ASC']);
    }

    /** @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int} */
    private function products(Shop $shop, Request $request, string $q): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('p.id AS id, p.name AS name, p.reference AS reference, p.barcode AS barcode, p.brand AS brand, p.purchasePrice AS purchasePrice, p.salePrice AS salePrice, p.quantity AS quantity, p.minStock AS minStock, p.description AS description, p.isActive AS isActive, p.photoMime AS photoMime, c.name AS categoryName')
            ->from(Product::class, 'p')
            ->leftJoin('p.category', 'c')
            ->andWhere('p.shop = :shop')
            ->setParameter('shop', $shop)
            ->orderBy('p.name', 'ASC');
        $this->applyLike($qb, $q, ['p.name', 'p.reference', 'p.barcode', 'p.brand', 'c.name']);

        return $this->paginate($qb, $request, 'p');
    }

    /** @return array{rows: list<Sale>, total: int, page: int, pages: int} */
    private function sales(Shop $shop, Request $request, string $q): array
    {
        $qb = $this->em->getRepository(Sale::class)->createQueryBuilder('s')
            ->leftJoin('s.customer', 'c')->addSelect('c')
            ->leftJoin('s.soldBy', 'u')->addSelect('u')
            ->andWhere('s.shop = :shop')
            ->setParameter('shop', $shop)
            ->orderBy('s.soldAt', 'DESC');
        $this->applyLike($qb, $q, ['s.reference', 'c.firstName', 'c.lastName', 'c.phone']);

        return $this->paginate($qb, $request, 's');
    }

    /** @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int} */
    private function movements(Shop $shop, Request $request): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('m.id AS id, m.type AS type, m.quantity AS quantity, m.quantityBefore AS quantityBefore, m.quantityAfter AS quantityAfter, m.reason AS reason, m.createdAt AS createdAt, p.name AS productName, p.reference AS productReference, u.firstName AS userFirst, u.lastName AS userLast')
            ->from(StockMovement::class, 'm')
            ->join('m.product', 'p')
            ->leftJoin('m.createdBy', 'u')
            ->andWhere('m.shop = :shop')
            ->setParameter('shop', $shop)
            ->orderBy('m.createdAt', 'DESC');

        return $this->paginate($qb, $request, 'm');
    }

    /** @return array{rows: list<PurchaseOrder>, total: int, page: int, pages: int} */
    private function purchases(Shop $shop, Request $request): array
    {
        $qb = $this->em->getRepository(PurchaseOrder::class)->createQueryBuilder('po')
            ->leftJoin('po.supplier', 's')->addSelect('s')
            ->leftJoin('po.createdBy', 'u')->addSelect('u')
            ->andWhere('po.shop = :shop')
            ->setParameter('shop', $shop)
            ->orderBy('po.createdAt', 'DESC');

        return $this->paginate($qb, $request, 'po', 'ppage');
    }

    /**
     * @param list<PurchaseOrder> $orders
     * @return array<int, list<array<string, mixed>>>
     */
    private function purchaseItems(array $orders): array
    {
        if ($orders === []) {
            return [];
        }

        $rows = $this->em->createQueryBuilder()
            ->select('IDENTITY(i.purchaseOrder) AS orderId, i.quantity AS quantity, i.receivedQuantity AS receivedQuantity, i.unitPrice AS unitPrice, p.name AS productName, p.reference AS productReference')
            ->from(PurchaseOrderItem::class, 'i')
            ->join('i.product', 'p')
            ->andWhere('i.purchaseOrder IN (:orders)')
            ->setParameter('orders', $orders)
            ->getQuery()
            ->getArrayResult();

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(int) $row['orderId']][] = $row;
        }

        return $grouped;
    }

    /** @return list<Inventory> */
    private function inventories(Shop $shop): array
    {
        return $this->em->getRepository(Inventory::class)->findBy(['shop' => $shop], ['createdAt' => 'DESC']);
    }

    /** @return array{rows: list<Customer>, total: int, page: int, pages: int} */
    private function customers(Shop $shop, Request $request, string $q): array
    {
        $qb = $this->em->getRepository(Customer::class)->createQueryBuilder('c')
            ->andWhere('c.shop = :shop')
            ->setParameter('shop', $shop)
            ->orderBy('c.lastName', 'ASC')
            ->addOrderBy('c.firstName', 'ASC');
        $this->applyLike($qb, $q, ['c.firstName', 'c.lastName', 'c.phone', 'c.email', 'c.address']);

        return $this->paginate($qb, $request, 'c');
    }

    /** @return array{rows: list<CustomerPayment>, total: int, page: int, pages: int} */
    private function customerPayments(Shop $shop, Request $request): array
    {
        $qb = $this->em->getRepository(CustomerPayment::class)->createQueryBuilder('cp')
            ->leftJoin('cp.customer', 'c')->addSelect('c')
            ->leftJoin('cp.recordedBy', 'u')->addSelect('u')
            ->andWhere('cp.shop = :shop')
            ->setParameter('shop', $shop)
            ->orderBy('cp.createdAt', 'DESC');

        return $this->paginate($qb, $request, 'cp', 'ppage');
    }

    /** @return array{rows: list<Expense>, total: int, page: int, pages: int} */
    private function expenses(Shop $shop, Request $request): array
    {
        $qb = $this->em->getRepository(Expense::class)->createQueryBuilder('e')
            ->leftJoin('e.recordedBy', 'u')->addSelect('u')
            ->andWhere('e.shop = :shop')
            ->setParameter('shop', $shop)
            ->orderBy('e.spentAt', 'DESC');

        return $this->paginate($qb, $request, 'e');
    }

    /** @return array{rows: list<CashSession>, total: int, page: int, pages: int} */
    private function cashSessions(Shop $shop, Request $request): array
    {
        $qb = $this->em->getRepository(CashSession::class)->createQueryBuilder('cs')
            ->leftJoin('cs.openedBy', 'o')->addSelect('o')
            ->leftJoin('cs.closedBy', 'c')->addSelect('c')
            ->andWhere('cs.shop = :shop')
            ->setParameter('shop', $shop)
            ->orderBy('cs.openedAt', 'DESC');

        return $this->paginate($qb, $request, 'cs', 'ppage');
    }

    /** @return list<ShopMember> */
    private function members(Shop $shop): array
    {
        return $this->em->getRepository(ShopMember::class)->createQueryBuilder('mb')
            ->innerJoin('mb.user', 'u')->addSelect('u')
            ->andWhere('mb.shop = :shop')
            ->setParameter('shop', $shop)
            ->orderBy('u.lastName', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /** @return array{rows: list<ActivityLog>, total: int, page: int, pages: int} */
    private function logs(Shop $shop, Request $request, string $q): array
    {
        $qb = $this->em->getRepository(ActivityLog::class)->createQueryBuilder('a')
            ->leftJoin('a.user', 'u')->addSelect('u')
            ->andWhere('a.shop = :shop')
            ->setParameter('shop', $shop)
            ->orderBy('a.createdAt', 'DESC');
        $this->applyLike($qb, $q, ['a.description', 'a.action', 'u.email', 'u.firstName', 'u.lastName']);

        return $this->paginate($qb, $request, 'a');
    }

    /** @param list<string> $fields */
    private function applyLike(QueryBuilder $qb, string $q, array $fields): void
    {
        if ($q === '' || $fields === []) {
            return;
        }

        $parts = [];
        foreach ($fields as $i => $field) {
            $parts[] = sprintf('%s LIKE :q%d', $field, $i);
        }
        $qb->andWhere('('.implode(' OR ', $parts).')');
        $like = '%'.addcslashes($q, '%_').'%';
        foreach ($fields as $i => $field) {
            $qb->setParameter('q'.$i, $like);
        }
    }

    /**
     * @return array{rows: list<mixed>, total: int, page: int, pages: int}
     */
    private function paginate(QueryBuilder $qb, Request $request, string $alias, string $pageParam = 'page'): array
    {
        $countQb = clone $qb;
        $countQb->resetDQLPart('orderBy');
        $countQb->select(sprintf('COUNT(DISTINCT %s.id)', $alias));
        $total = (int) $countQb->getQuery()->getSingleScalarResult();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $request->query->getInt($pageParam, 1)), $pages);

        $rows = $qb
            ->setFirstResult(($page - 1) * self::PER_PAGE)
            ->setMaxResults(self::PER_PAGE)
            ->getQuery()
            ->getResult();

        return [
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ];
    }

    private function searchTerm(Request $request): string
    {
        $q = trim((string) $request->query->get('q', ''));

        return mb_substr($q, 0, 80);
    }

    /** @return array<string, array<string, string>> */
    private function labels(): array
    {
        return [
            'saleStatus' => [
                Sale::STATUS_COMPLETED => 'Terminée',
                Sale::STATUS_PENDING => 'En attente',
                Sale::STATUS_CANCELLED => 'Annulée',
            ],
            'payment' => [
                Sale::PAYMENT_CASH => 'Espèces',
                Sale::PAYMENT_CARD => 'Carte',
                Sale::PAYMENT_MOBILE => 'Mobile money',
                Sale::PAYMENT_CREDIT => 'Crédit',
            ],
            'stock' => [
                StockMovement::TYPE_IN => 'Entrée',
                StockMovement::TYPE_OUT => 'Sortie',
                StockMovement::TYPE_ADJUSTMENT => 'Ajustement',
                StockMovement::TYPE_SALE => 'Vente',
                StockMovement::TYPE_PURCHASE => 'Achat',
                StockMovement::TYPE_INVENTORY => 'Inventaire',
            ],
            'purchase' => [
                PurchaseOrder::STATUS_DRAFT => 'Brouillon',
                PurchaseOrder::STATUS_ORDERED => 'Commandée',
                PurchaseOrder::STATUS_PARTIAL => 'Réception partielle',
                PurchaseOrder::STATUS_RECEIVED => 'Reçue',
                PurchaseOrder::STATUS_CANCELLED => 'Annulée',
            ],
            'inventoryType' => [
                Inventory::TYPE_FULL => 'Complet',
                Inventory::TYPE_PARTIAL => 'Partiel',
            ],
            'inventoryStatus' => [
                Inventory::STATUS_DRAFT => 'Brouillon',
                Inventory::STATUS_COMPLETED => 'Clôturé',
            ],
            'cash' => [
                CashSession::STATUS_OPEN => 'Ouverte',
                CashSession::STATUS_CLOSED => 'Fermée',
            ],
            'subPayment' => [
                Payment::STATUS_PENDING => 'En attente',
                Payment::STATUS_PAID => 'Payé',
                Payment::STATUS_FAILED => 'Échoué',
            ],
            'subscription' => [
                Subscription::STATUS_ACTIVE => 'Actif',
                Subscription::STATUS_EXPIRED => 'Expiré',
                Subscription::STATUS_CANCELLED => 'Résilié',
            ],
            'plan' => [
                Subscription::PLAN_FREE => 'Gratuit',
                Subscription::PLAN_BASIC => 'Basique',
                Subscription::PLAN_PRO => 'Pro',
            ],
        ];
    }
}
