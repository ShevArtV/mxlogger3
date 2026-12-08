<?php

declare(strict_types=1);

namespace MxLogger\Helpers;

use MODX\Revolution\modUser;
use MODX\Revolution\modX;

/**
 * Общий построитель условий фильтрации логов для грида.
 * Используется и в GetList (выборка), и в Clear (очистка), чтобы фильтры
 * очистки гарантированно совпадали с тем, что видно в гриде.
 *
 * Условия по колонкам — ключами xPDO ('col:LIKE' => value): имя колонки
 * экранируется, значение уходит привязкой. Сырые фрагменты — только с
 * цифрами или тэгами, нормализованными до [a-z0-9].
 *
 * @package MxLogger\Helpers
 */
class LogFilters
{
    /**
     * Построить массив условий ($where) по свойствам процессора.
     * Формат совместим с xPDOQuery::where().
     *
     * @param array $p Свойства процессора (getProperties()).
     */
    public static function build(modX $modx, array $p): array
    {
        $where = [];

        $clause = TagFilter::clause(
            $modx,
            self::raw($p, 'tags', self::raw($p, 'tag')),
            (string) self::raw($p, 'tags_match', 'any')
        );
        if ($clause !== '') {
            $where[] = $clause;
        }

        $level = self::val($p, 'level');
        if ($level !== '') {
            $where['level'] = $level;
        }

        $processUid = self::val($p, 'process_uid');
        if ($processUid !== '') {
            $where['process_uid'] = $processUid;
        }

        $userId = self::raw($p, 'user_id');
        if ($userId !== null && $userId !== '') {
            $where['user_id'] = (int) $userId;
        }

        $class = self::val($p, 'class');
        if ($class !== '') {
            $where['class:LIKE'] = '%' . self::escapeLike($class) . '%';
        }

        $dateFrom = self::val($p, 'date_from');
        if ($dateFrom !== '' && ($tsFrom = strtotime($dateFrom))) {
            $where['createdon:>='] = $tsFrom;
        }
        $dateTo = self::val($p, 'date_to');
        if ($dateTo !== '' && ($tsTo = strtotime($dateTo))) {
            $where['createdon:<='] = $tsTo;
        }

        $query = self::val($p, 'query');
        if ($query !== '') {
            $where[] = self::search($query);
        }

        // Пользователь / сессия / ip — отдельной группой (AND к остальным):
        // session_id, ip, user_id по числу и по username. Пользователи по имени
        // выбираются отдельным запросом — подзапрос в where был бы сырой строкой.
        $ident = self::val($p, 'ident');
        if ($ident !== '') {
            $like = '%' . self::escapeLike($ident) . '%';
            $or = ['session_id:LIKE' => $like, 'OR:ip:LIKE' => $like];
            $users = $modx->newQuery(modUser::class, ['username:LIKE' => $like]);
            $users->select('id');
            $ids = ($users->prepare() && $users->stmt->execute()) ? $users->stmt->fetchAll(\PDO::FETCH_COLUMN) : [];
            if (ctype_digit($ident)) {
                $ids[] = $ident;
            }
            if ($ids) {
                $or['OR:user_id:IN'] = array_map('intval', $ids);
            }
            $where[] = $or;
        }

        return $where;
    }

    /** Есть ли хотя бы один активный фильтр (т.е. очистка будет не полной). */
    public static function hasAny(modX $modx, array $p): bool
    {
        return self::build($modx, $p) !== [];
    }

    /**
     * Поиск по тексту: сообщение, класс, метод, файл, строка и склеенные формы
     * из грида «class::function» и «file:line». Склейки разложены на условия по
     * колонкам: в имени класса и номере строки двоеточий нет, поэтому разделитель
     * однозначно находится по первому (class::function) и последнему (file:line)
     * двоеточию запроса. Группа начинается с условия без «OR:» — к остальным
     * фильтрам она присоединяется через AND.
     */
    private static function search(string $q): array
    {
        $like = '%' . self::escapeLike($q) . '%';
        $or = [
            'message:LIKE' => $like,
            'OR:class:LIKE' => $like,
            'OR:function:LIKE' => $like,
            'OR:file:LIKE' => $like,
        ];
        if (ctype_digit($q)) {
            $or[] = ['OR:line:IS NOT' => null, "CAST(`line` AS CHAR) LIKE '%{$q}%'"];
        }
        $pos = strpos($q, ':');
        if ($pos === false) {
            return $or;
        }

        $head = substr($q, 0, $pos);
        $rest = substr($q, $pos);
        $class = $function = null;
        if (str_starts_with($rest, '::')) {
            [$class, $function] = [$head, substr($rest, 2)];
        } elseif ($rest === ':') {
            [$class, $function] = [$head, ''];
        } elseif ($head === '') {
            [$class, $function] = ['', substr($rest, 1)];
        }
        if ($class !== null) {
            $or[] = [
                'OR:class:LIKE' => '%' . self::escapeLike($class),
                'AND:function:LIKE' => self::escapeLike($function) . '%',
            ];
        }

        $cut = (int) strrpos($q, ':');
        $line = substr($q, $cut + 1);
        if ($line === '' || ctype_digit($line)) {
            $or[] = [
                'OR:file:LIKE' => '%' . self::escapeLike(substr($q, 0, $cut)),
                "CAST(`line` AS CHAR) LIKE '{$line}%'",
            ];
        }

        return $or;
    }

    /** Экранировать служебные символы LIKE: \, % и _ ищутся буквально. */
    private static function escapeLike(string $s): string
    {
        return addcslashes($s, '\\%_');
    }

    /** Значение свойства как обрезанная строка ('' если нет). */
    private static function val(array $p, string $k): string
    {
        return isset($p[$k]) ? trim((string) $p[$k]) : '';
    }

    /** Сырое значение свойства с дефолтом. */
    private static function raw(array $p, string $k, $default = null)
    {
        return $p[$k] ?? $default;
    }
}
