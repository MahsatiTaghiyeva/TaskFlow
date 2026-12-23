<?php
declare(strict_types=1);

final class Task
{
    public function __construct(private PDO $db) {}

    public function all(array $filters = []): array
    {
        $sql = "SELECT t.id, t.title, t.description, t.due_date, t.created_at,
                       t.updated_at, t.is_archived, t.priority_id, t.status_id, t.category_id,
                       c.name AS category, p.name AS priority, s.name AS status
                FROM tasks t
                JOIN categories c ON c.id=t.category_id
                JOIN priorities p ON p.id=t.priority_id
                JOIN statuses s ON s.id=t.status_id
                WHERE 1=1";
        $params = [];

        foreach (['status' => 't.status_id', 'category' => 't.category_id', 'priority' => 't.priority_id'] as $key => $column) {
            if (!empty($filters[$key])) {
                $sql .= " AND {$column} = :{$key}";
                $params[$key] = (int)$filters[$key];
            }
        }
        if (!empty($filters['search'])) {
            $sql .= " AND (t.title LIKE :search OR t.description LIKE :search)";
            $params['search'] = '%' . $filters['search'] . '%';
        }
        if (!empty($filters['date_from'])) {
            $sql .= " AND t.due_date >= :date_from";
            $params['date_from'] = $filters['date_from'];
        }
        if (!empty($filters['date_to'])) {
            $sql .= " AND t.due_date <= :date_to";
            $params['date_to'] = $filters['date_to'];
        }

        $archived = ($filters['archived'] ?? '0') === '1';
        $sql .= " AND t.is_archived = :archived";
        $params['archived'] = $archived ? 1 : 0;

        $sortMap = [
            'created_desc' => 't.created_at DESC',
            'created_asc' => 't.created_at ASC',
            'due_asc' => 't.due_date IS NULL, t.due_date ASC',
            'due_desc' => 't.due_date DESC',
            'priority_desc' => 't.priority_id DESC, t.created_at DESC',
            'title_asc' => 't.title ASC',
        ];
        $sort = $filters['sort'] ?? 'created_desc';
        $sql .= ' ORDER BY ' . ($sortMap[$sort] ?? $sortMap['created_desc']);

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $tasks = $stmt->fetchAll();

        $tagStmt = $this->db->prepare(
            'SELECT tg.id, tg.name FROM tags tg
             JOIN task_tags tt ON tt.tag_id=tg.id
             WHERE tt.task_id=:task_id ORDER BY tg.name'
        );
        foreach ($tasks as &$task) {
            $tagStmt->execute(['task_id' => $task['id']]);
            $task['tags'] = $tagStmt->fetchAll();
        }
        unset($task);
        return $tasks;
    }

    public function find(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM tasks WHERE id=:id');
        $stmt->execute(['id' => $id]);
        $task = $stmt->fetch();
        if (!$task) return null;
        $tags = $this->db->prepare('SELECT tag_id FROM task_tags WHERE task_id=:id');
        $tags->execute(['id' => $id]);
        $task['tags'] = array_map('intval', $tags->fetchAll(PDO::FETCH_COLUMN));
        return $task;
    }

    public function save(array $data, ?int $id = null): int
    {
        $this->db->beginTransaction();
        try {
            if ($id === null) {
                $stmt = $this->db->prepare(
                    'INSERT INTO tasks (title,description,due_date,priority_id,status_id,category_id)
                     VALUES (:title,:description,:due_date,:priority_id,:status_id,:category_id)'
                );
            } else {
                $stmt = $this->db->prepare(
                    'UPDATE tasks SET title=:title, description=:description, due_date=:due_date,
                     priority_id=:priority_id, status_id=:status_id, category_id=:category_id
                     WHERE id=:id'
                );
            }
            $params = [
                'title' => $data['title'], 'description' => $data['description'],
                'due_date' => $data['due_date'], 'priority_id' => $data['priority_id'],
                'status_id' => $data['status_id'], 'category_id' => $data['category_id'],
            ];
            if ($id !== null) $params['id'] = $id;
            $stmt->execute($params);
            $taskId = $id ?? (int)$this->db->lastInsertId();

            $this->db->prepare('DELETE FROM task_tags WHERE task_id=:id')->execute(['id' => $taskId]);
            $insert = $this->db->prepare('INSERT INTO task_tags (task_id,tag_id) VALUES (:task_id,:tag_id)');
            foreach ($data['tags'] as $tagId) {
                $insert->execute(['task_id' => $taskId, 'tag_id' => $tagId]);
            }
            $this->db->commit();
            return $taskId;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    public function updateStatus(int $id, int $statusId): bool
    {
        $stmt = $this->db->prepare('UPDATE tasks SET status_id=:status WHERE id=:id');
        $stmt->execute(['status' => $statusId, 'id' => $id]);
        return $stmt->rowCount() > 0 || $this->find($id) !== null;
    }

    public function archive(int $id, bool $archived): bool
    {
        $stmt = $this->db->prepare('UPDATE tasks SET is_archived=:archived WHERE id=:id');
        $stmt->execute(['archived' => $archived ? 1 : 0, 'id' => $id]);
        return $this->find($id) !== null;
    }

    public function delete(int $id): bool
    {
        $stmt = $this->db->prepare('DELETE FROM tasks WHERE id=:id');
        $stmt->execute(['id' => $id]);
        return $stmt->rowCount() > 0;
    }

    public function statistics(): array
    {
        $summary = $this->db->query(
            "SELECT COUNT(*) total,
             SUM(status_id=1) pending, SUM(status_id=2) in_progress,
             SUM(status_id=3) completed, SUM(status_id=4) cancelled,
             SUM(due_date < CURDATE() AND status_id NOT IN (3,4) AND is_archived=0) overdue,
             SUM(due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)
                 AND status_id NOT IN (3,4) AND is_archived=0) upcoming
             FROM tasks WHERE is_archived=0"
        )->fetch();
        $summary = array_map(static fn($v) => (int)($v ?? 0), $summary);
        $summary['completion_rate'] = $summary['total'] > 0
            ? round(($summary['completed'] / $summary['total']) * 100, 1) : 0;

        $byStatus = $this->db->query(
            'SELECT s.name label, COUNT(t.id) total FROM statuses s
             LEFT JOIN tasks t ON t.status_id=s.id AND t.is_archived=0
             GROUP BY s.id,s.name ORDER BY s.id'
        )->fetchAll();
        $byPriority = $this->db->query(
            'SELECT p.name label, COUNT(t.id) total FROM priorities p
             LEFT JOIN tasks t ON t.priority_id=p.id AND t.is_archived=0
             GROUP BY p.id,p.name ORDER BY p.id'
        )->fetchAll();
        $byCategory = $this->db->query(
            'SELECT c.name label, COUNT(t.id) total FROM categories c
             LEFT JOIN tasks t ON t.category_id=c.id AND t.is_archived=0
             GROUP BY c.id,c.name ORDER BY c.name'
        )->fetchAll();
        return ['summary' => $summary, 'by_status' => $byStatus,
                'by_priority' => $byPriority, 'by_category' => $byCategory];
    }

    public function exportRows(array $filters = []): array
    {
        return $this->all($filters);
    }
}
