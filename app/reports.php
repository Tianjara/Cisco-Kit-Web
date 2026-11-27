<?php
declare(strict_types=1);

/**
 * Classe ReportBuilder — centralise les requêtes de reporting.
 * Démonstration de la séparation logique métier / SQL.
 */
final class ReportBuilder
{
    public function __construct(private PDO $pdo) {}

    /** Stock théorique à une date donnée (reconstitution historique). */
    public function stockAtDate(string $date): array
    {
        $sql = "SELECT k.id, k.reference, k.name,
                       COALESCE(SUM(CASE
                           WHEN m.movement_type='ENTREE' AND m.movement_date <= :d THEN m.quantity
                           WHEN m.movement_type='SORTIE' AND m.movement_date <= :d THEN -m.quantity
                           WHEN m.movement_type='AJUSTEMENT' AND m.movement_date <= :d THEN m.quantity
                           ELSE 0 END), 0) AS stock_at_date
                FROM kits k
                LEFT JOIN stock_movements m ON m.kit_id = k.id
                WHERE k.active = 1
                GROUP BY k.id, k.reference, k.name
                ORDER BY k.name";
        $q = $this->pdo->prepare($sql);
        $q->execute([':d' => $date]);
        return $q->fetchAll();
    }

    /** Mouvements entre deux dates, filtrables par kit. */
    public function movementsBetween(string $from, string $to, ?int $kitId = null): array
    {
        $sql = "SELECT m.movement_date, k.reference, k.name kit_name,
                       m.movement_type, m.quantity, m.reference AS doc_ref,
                       u.name AS agent, m.note
                FROM stock_movements m
                JOIN kits k ON k.id = m.kit_id
                JOIN users u ON u.id = m.user_id
                WHERE m.movement_date BETWEEN :f AND :t";
        $args = [':f' => $from, ':t' => $to];
        if ($kitId) { $sql .= ' AND m.kit_id = :k'; $args[':k'] = $kitId; }
        $sql .= ' ORDER BY m.movement_date DESC, m.id DESC';
        $q = $this->pdo->prepare($sql);
        $q->execute($args);
        return $q->fetchAll();
    }

    /** Distributions par établissement. */
    public function distributionsBySchool(string $from, string $to): array
    {
        $q = $this->pdo->prepare(
            "SELECT s.code, s.name AS school, s.commune,
                    COUNT(DISTINCT d.id) AS operations,
                    COALESCE(SUM(di.quantity), 0) AS total_qty
             FROM distributions d
             JOIN schools s ON s.id = d.school_id
             LEFT JOIN distribution_items di ON di.distribution_id = d.id
             WHERE d.distribution_date BETWEEN :f AND :t
             GROUP BY s.id, s.code, s.name, s.commune
             ORDER BY total_qty DESC"
        );
        $q->execute([':f' => $from, ':t' => $to]);
        return $q->fetchAll();
    }

    /** Distributions par kit. */
    public function distributionsByKit(string $from, string $to): array
    {
        $q = $this->pdo->prepare(
            "SELECT k.reference, k.name AS kit, k.unit,
                    COALESCE(SUM(di.quantity), 0) AS total_qty
             FROM distribution_items di
             JOIN kits k ON k.id = di.kit_id
             JOIN distributions d ON d.id = di.distribution_id
             WHERE d.distribution_date BETWEEN :f AND :t
             GROUP BY k.id, k.reference, k.name, k.unit
             ORDER BY total_qty DESC"
        );
        $q->execute([':f' => $from, ':t' => $to]);
        return $q->fetchAll();
    }

    /** Comparaison année N vs année N-1. */
    public function compareYears(int $y1, int $y2): array
    {
        $q = $this->pdo->prepare(
            "SELECT YEAR(d.distribution_date) AS annee,
                    COUNT(DISTINCT d.id) AS operations,
                    COALESCE(SUM(di.quantity), 0) AS total_qty
             FROM distributions d
             LEFT JOIN distribution_items di ON di.distribution_id = d.id
             WHERE YEAR(d.distribution_date) IN (:y1, :y2)
             GROUP BY YEAR(d.distribution_date)
             ORDER BY annee"
        );
        $q->execute([':y1' => $y1, ':y2' => $y2]);
        return $q->fetchAll();
    }
}