SELECT
    p.id AS product_id,
    p.name,
    COALESCE(s.total_qty, 0) AS total_qty,
    COALESCE(s.revenue, 0) AS revenue,
    COALESCE(s.orders_count, 0) AS orders_count
FROM products p
LEFT JOIN (
    SELECT
        oi.product_id,
        SUM(oi.qty) AS total_qty,
        SUM(oi.qty * oi.price) AS revenue,
        COUNT(DISTINCT oi.order_id) AS orders_count
    FROM orders o
    INNER JOIN order_items oi ON oi.order_id = o.id
    WHERE o.status = 'paid'
      AND o.created_at >= '2026-11-01'
      AND o.created_at < '2026-12-01'
    GROUP BY oi.product_id
) s ON s.product_id = p.id
ORDER BY revenue DESC, p.name ASC;
