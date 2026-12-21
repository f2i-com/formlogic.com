<?php
declare(strict_types=1);

/**
 * Static index for approved local PHP fixtures. No source code from a pack is included or executed.
 * Run with php scripts/audit-domain-fixtures.php PATH_TO_APPROVED_PROJECTS
 */
use PhpParser\{Node, NodeTraverser, NodeVisitorAbstract, ParserFactory};
use PhpParser\Node\{Expr, Scalar};

require dirname(__DIR__) . '/formlogic/backend/vendor/autoload.php';

if (PHP_SAPI !== 'cli' || $argc !== 2 || !is_dir($argv[1])) {
    fwrite(STDERR, "Pass the approved projects directory as the only argument.\n");
    exit(2);
}
$source = realpath($argv[1]);
$docs = dirname(__DIR__) . '/docs/workspace';
if (!is_file($source . '/FL-001/tests/acceptance.test.php') && !is_file($source . '/FoodOrders/tests/acceptance.test.php')) {
    fwrite(STDERR, "No expected acceptance fixtures at the supplied root. The audit was left alone.\n");
    exit(2);
}
$parser = (new ParserFactory())->createForNewestSupportedVersion();

// Manually read business cases, pinned to the baseline blob. A changed test must be reviewed again.
// Each entry gives the digest prefix, operation, inputs, expected result and counterexample.
$reviewed = [
    'FL-001' => ['84ff92d9058dbbe5', 'Hire all available drills L240', 'Three drills from 1 to 3 June 2026 L246-249',
        'Three booked and none available for the same dates L252-260', 'A later request for three returns 409 with only two available L333-343'],
    'FL-018' => ['453a2407e09c2985', 'Revise the painted area of an approved surface L603', 'One door 1 m wide by 2 m high L604-608',
        'Net area changes from 28 to 26 square metres and approval returns to pending L610-612', 'Starting with pending approval returns 409 unapproved_selections_exist L451-456',
        'POST starts the approved job. Estimate changes to in_progress L562-566'],
    'FL-149' => ['8ce7fd5556db1f1d', 'Book a room and a portable ultrasound L316', 'Room 1 on 8 June 2026 from 09:00 to 10:30 L316-325',
        'Room fee 9,000 cents plus equipment fee 2,500 cents L328-329', 'Same device in Room 2 at the same time returns 409 device_conflict L332-342'],
    'FL-151' => ['eadb428fcd6149f8', 'Call the next eligible walk-in L299', 'Chair 2 calls at 09:08 while ticket 1 is reserved for another barber L299-305',
        'Ticket 2 waits four minutes and takes chair 2. Ticket 1 takes chair 1 later L300-311', 'Calling again on occupied chair 1 returns chair_not_available L315'],
    'FL-111' => ['ac25bfc752241d46', 'Hand over the day shift L395', 'Two unresolved actions and one resolved action L342, L395-409',
        'Shift marked handed over. Only two actions carry forward L411-415', 'Changing the original owner or shift returns 409 immutable_origin_history L524-534'],
    'FL-112' => ['cbcca49eb5528830', 'Issue a weighbridge docket L312', '50,000 kg order, gross 22,400 kg, tare 12,400 kg L273, L312-322',
        '10,000 kg dispatched and 40,000 kg remaining L323-328', 'Out-of-service truck returns 409 truck_unavailable L296-304'],
    'FL-113' => ['85cc70eda8008280', 'Fit a spare engine L221', 'ENG-3516-A001 into HT-101 L221-222',
        'Component marked fitted. Replay is idempotent L222-230', 'Fitting to another machine returns 409 component_already_fitted L232-234'],
    'FL-115' => ['937e65b00faf1ed6', 'Transfer stock between piles L238', '50 t from ROM-1 with 200 t to LG-2 with 30 t L235-246',
        'Source loses 50,000 kg and destination gains 50,000 kg. Total conserved L247-256', 'Transferring to the same pile returns 422 L282-283'],
    'FL-116' => ['9b548d08c806123d', 'Group defects into a grader work order L379-390', 'REQ-101 and REQ-102 on SEC-T1 L389-396',
        'WO-301 is scheduled with two links L392-396', 'Linking REQ-101 a second time returns 409 request_already_linked L403-411'],
    'FL-117' => ['8f7f333b2adf5b17', 'Measure overlapping equipment stops L286', '08:00-08:30 and 08:10-08:40 L286-311',
        '60 raw minutes minus 20 overlapping minutes gives 40 elapsed L327-331', 'Closing a shift before review returns 409 L441-442'],
    'DogWalking' => ['7eb8ab2007ae4356', 'Book and replay a walk L39-40', '2027-01-09, 08:00, 45 minutes L28',
        'The replay returns the same confirmed appointment L41-45', '08:44 conflicts with 409. 08:45 is available L52-53', 'PUT moves walk to 07:30. Poll sees edit L56-57'],
    'FoodOrders' => ['4468ee59b05c187b', 'Create a pickup order L55', 'Two pizzas at 1,950 cents and one drink at 450 cents L36-42',
        'One phone ticket for 4,350 cents. Replay leaves queue unchanged L57-61', 'Changing the pickup time on replay returns 409 L63', 'PUT changes menu price. Poll sees edit L64-65'],
];

function label(string $value): string
{
    // Fixture captions are evidence only. Keep a single readable line and withhold potential contact details.
    $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    if (preg_match('/(?:https?:|secret|@|token|password|[0-9]{8,})/i', $value)) return '';
    return mb_strlen($value) <= 126 ? $value : '';
}

function literal(?Node $node): ?string
{
    if ($node instanceof Scalar\Int_ || $node instanceof Scalar\Float_) return (string) $node->value;
    if ($node instanceof Scalar\String_) return $node->value;
    if ($node instanceof Expr\ConstFetch && in_array((string) $node->name, ['true','false','null'], true)) return (string) $node->name;
    if ($node instanceof Expr\UnaryMinus && $node->expr instanceof Scalar\Int_) return '-' . $node->expr->value;
    return null;
}

function symbol(?Node $node): ?string
{
    return $node instanceof Expr\Variable && is_string($node->name) ? $node->name : null;
}

function functionName(Expr\FuncCall $call): string
{
    return strtolower($call->name instanceof Node\Name ? (string) $call->name : (symbol($call->name) ?? ''));
}

function route(?Node $node): string
{
    if ($node instanceof Scalar\String_) return $node->value;
    if ($node instanceof Scalar\InterpolatedString) {
        return implode('', array_map(fn($part) => $part instanceof Node\InterpolatedStringPart ? $part->value : '{id}', $node->parts));
    }
    if ($node instanceof Expr\BinaryOp\Concat) return route($node->left) . route($node->right);
    return '{id}';
}

function inputs(array $args, array $arrays = []): string
{
    $refs = [];
    foreach ($args as $arg) {
        $value = $arg->value;
        $symbol = symbol($value);
        $at = '';
        if ($symbol && preg_match('/payload|body|data$/i', $symbol) && isset($arrays[$symbol])) {
            $value = $arrays[$symbol];
            $at = ' L' . $value->getStartLine();
        }
        if ($symbol && !preg_match('/owner|admin|actor|identity|header|staff|viewer|role|auth|user|query|manager|supervisor|organiser/i', $symbol)) $refs[] = '$' . $symbol;
        if ($value instanceof Expr\BinaryOp\Plus) $value = $value->left;
        if (!$value instanceof Expr\Array_) continue;
        $fields = [];
        foreach ($value->items as $item) {
            $key = literal($item?->key);
            if (!$key || !preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,36}$/D', $key)
                || preg_match('/token|csrf|password|secret|phone|email|address|internal|user_id|owner_id|role_id|request_id|bearer|api_key/i', $key)) continue;
            $v = literal($item->value);
            // Only reproduce numeric measures, formatted dates/times and short state labels.
            $show = $v !== null && !preg_match('/(?:name|code|number|mobile|contact|reference|account|_id|notes|description|text|memo|comment)/i', $key)
                && (preg_match('/^(?:-?\d{1,7}(\.\d+)?|\d{4}-\d\d-\d\d(?:[ T]\d\d:\d\d(?::\d\d)?)?|\d\d:\d\d(?::\d\d)?|true|false)$/D', $v)
                    || (preg_match('/status|type|mode|state|reason_code|method|action|category|direction|unit/', $key) && preg_match('/^[a-z_]{2,24}$/D', $v)));
            $weight = ($show ? 10 : 0) + (int) preg_match('/_id$|qty|amount|price|_cents|date|status|time|hours|type|state|quantity|duration|weight|_kg/i', $key);
            if ($key === 'version') $weight -= 12;
            $valueLabel = $show ? '=' . $v : '';
            if (!$show && $item->value instanceof Expr\Array_ && !array_filter($item->value->items, fn($i)=>!$i || $i->unpack || $i->key)) {
                $valueLabel = '[' . count($item->value->items) . ']';
            } elseif (!$show && ($ref = symbol($item->value)) && preg_match('/_ids?$|date|code|options$/', $key)) {
                $valueLabel = '=$' . $ref;
            } elseif (!$show && $item->value instanceof Scalar\String_ && preg_match('/^(?:.*_)?(?:code|reference)$/D', $key)
                && preg_match('/^[A-Z][A-Z0-9_-]{1,22}$/D', $v) && !preg_match('/\d{8,}/', $v)) {
                $valueLabel = '=' . $v;
            }
            $fields[$key . $valueLabel] = $weight;
        }
        if (!$fields) continue;
        arsort($fields);
        return implode(', ', array_slice(array_keys($fields), 0, 4)) . $at;
    }
    return $refs[0] ?? '';
}

/** Index literal calls, then match the status assertion to its actual response binding in the same scope. */
final class DomainIndex extends NodeVisitorAbstract
{
    public array $requests = [];
    public array $opens = [];
    public array $helpers = [];
    private array $assigned = [];
    private array $bound = [];
    private array $scopes = [];
    private array $arrays = [];

    public function enterNode(Node $node)
    {
        if ($node instanceof Node\FunctionLike) {
            $this->helpers[] = [$node->getStartLine(), $node->getEndLine()];
            $this->scopes[] = [$this->assigned, $this->arrays];
            $this->assigned = $this->arrays = [];
        }
        if ($node instanceof Expr\Assign && ($name = symbol($node->var))) {
            unset($this->assigned[$name], $this->arrays[$name]);
            if ($node->expr instanceof Expr\Array_) $this->arrays[$name] = $node->expr;
            if ($node->expr instanceof Expr\FuncCall) $this->bound[spl_object_id($node->expr)] = $name;
            if (($node->expr instanceof Expr\StaticCall && $node->expr->name instanceof Node\Identifier && preg_match('/^(?:create|boot)$/i', (string) $node->expr->name))
                || ($node->expr instanceof Expr\FuncCall && preg_match('/^bootApp/i', functionName($node->expr)))) {
                $this->opens[$name][] = $node->getStartLine();
            }
        }
        if (!$node instanceof Expr\FuncCall) return null;
        foreach ($node->args as $i => $arg) {
            $method = literal($arg->value ?? null);
            if (!in_array($method, ['GET','POST','PUT','PATCH','DELETE'], true)) continue;
            $path = explode('?', route($node->args[$i + 1]->value ?? null))[0];
            if (!preg_match('~^/api/[a-zA-Z0-9_{}./-]+$~D', $path)) continue;
            $id = spl_object_id($node);
            if (isset($this->bound[$id])) $this->assigned[$this->bound[$id]] = $id;
            $this->requests[$id] = [
                'method'=>$method, 'route'=>substr($path, 5), 'line'=>$node->getStartLine(),
                'helper'=>functionName($node), 'scope'=>count($this->scopes),
                'inputs'=>inputs(array_slice($node->args, $i + 2), $this->arrays), 'status'=>null, 'checks'=>[],
                'app'=>$i ? symbol($node->args[$i - 1]->value ?? null) : null,
            ];
            break;
        }
        return null;
    }

    public function leaveNode(Node $node)
    {
        if ($node instanceof Node\FunctionLike) [$this->assigned, $this->arrays] = array_pop($this->scopes);
        if (!$node instanceof Expr\FuncCall || !$node->args) return null;
        $name = functionName($node);
        $pair = in_array($name, ['assertequal','assertequals','asserteq','assertsame','same','eq','teq','expecteq'], true);
        if (!$pair && !preg_match('/^(?:asserttrue|check|ok|assert|tassert|t_assert|ensure|expect|assertok|tcheck|must|verify)$/', $name)) return null;
        $line = $node->getStartLine();
        $caption = label(literal($node->args[$pair ? 2 : 1]->value ?? null) ?? '');
        $a = $node->args[0]->value ?? null;
        $b = $node->args[1]->value ?? null;
        if (!$pair && $a instanceof Scalar\String_ && $b instanceof Expr) {
            $caption = label($a->value);
            $a = $b;
        }
        if ($pair && $a && $b) {
            $this->compare($a, $b, $line, $caption);
        } elseif ($a) {
            $this->test($a, $line, $caption);
        }
        return null;
    }

    private function test(Expr $expr, int $line, string $caption): void
    {
        if ($expr instanceof Expr\BinaryOp\BooleanAnd || $expr instanceof Expr\BinaryOp\LogicalAnd) {
            $this->test($expr->left, $line, $caption);
            $this->test($expr->right, $line, $caption);
        } elseif ($expr instanceof Expr\BinaryOp\Identical || $expr instanceof Expr\BinaryOp\Equal) {
            $this->compare($expr->left, $expr->right, $line, $caption);
        } elseif ($expr instanceof Expr\FuncCall && in_array(functionName($expr), ['str_contains','str_starts_with'], true)) {
            $arg = $expr->args[0]->value ?? null;
            $id = $arg instanceof Expr\ArrayDimFetch ? $this->id($arg->var) : null;
            if ($id && in_array(literal($arg->dim), ['body','text','raw','csv'], true)) {
                $this->requests[$id]['content'] = $line;
            }
        }
    }

    private function id(Expr $expr): ?int
    {
        $id = $expr instanceof Expr\FuncCall ? spl_object_id($expr) : ($this->assigned[symbol($expr) ?? ''] ?? null);
        return isset($this->requests[$id]) ? $id : null;
    }

    private function compare(Expr $left, Expr $right, int $line, string $caption): void
    {
        $v = literal($right);
        if ($v === null) { $v = literal($left); $left = $right; }
        if ($v === null) return;
        $count = $left instanceof Expr\FuncCall && functionName($left) === 'count';
        if ($count) $left = $left->args[0]->value ?? null;
        while ($left instanceof Expr\Cast || $left instanceof Expr\BinaryOp\Coalesce) {
            $left = $left instanceof Expr\Cast ? $left->expr : $left->left;
        }
        $keys = [];
        while ($left instanceof Expr\ArrayDimFetch) {
            array_unshift($keys, literal($left->dim));
            $left = $left->var;
        }
        if (!$keys || !$left instanceof Expr || !($id = $this->id($left))) return;
        $r =& $this->requests[$id];
        if ($line > $r['line'] + 45 || $line < $r['line'] - 2) return;
        if (!$count && count($keys) === 1 && in_array($keys[0], ['status','statusCode','http','code'], true)
            && preg_match('/^[24]\d\d$/D', $v)) {
            $r['status'] = (int) $v;
            $r['verified'] = $line;
            $r['caption'] = $caption;
            return;
        }
        $field = end($keys);
        if (!is_string($field) || !preg_match('/^[a-zA-Z_]\w*$/D', $field)
            || preg_match('/token|secret|email|name|_id|phone|address|memo|^id$|^version$|internal/i', $field)
            || !preg_match('/^(?:-?\d{1,7}(?:\.\d+)?|[a-z][a-z_]{1,30}|\d{4}-\d\d-\d\d|\d\d:\d\d)$/D', $v)) return;
        $parent = $keys[count($keys)-2] ?? null;
        if (is_string($parent) && !in_array($parent, ['body','json','data','result'], true)
            && preg_match('/^[a-zA-Z_]\w*$/D', $parent)) $field = $parent . '.' . $field;
        $r['checks'][] = [($count ? 'count(' . $field . ')' : $field) . '=' . $v, $line];
    }
}

function business(array $r): bool
{
    return !preg_match('~^(?:setup|settings|health|bootstrap|session|auth|team|demo|sample|config|audit|memberships/permissions|users)(?:/|$)~i', $r['route']);
}

function best(array $candidates, callable $weight): ?array
{
    $top = null;
    foreach ($candidates as $candidate) {
        $score = $weight($candidate);
        if ($score !== null && ($top === null || $score > $top['score'])) $top = $candidate + ['score'=>$score];
    }
    return $top;
}

function checked(array $r): string
{
    return $r['method'] . ' ' . $r['route'] . ' L' . $r['line'] . ' → ' . $r['status'] . ' L' . $r['verified'];
}

function summarize(DomainIndex $index, string $source, ?array $pinned): array
{
    $requests = array_values(array_filter($index->requests, 'business'));
    $edits = array_filter($requests, fn($r) => in_array($r['method'], ['PATCH','PUT'], true)
        && $r['status'] >= 200 && $r['status'] < 300);
    $edit = best($edits, fn($r) => min(4,count($r['checks'])) + (int)(bool)$r['inputs']);
    $update = $edit ? checked($edit) : '';
    if ($edit && $edit['checks']) $update .= ' • ' . implode(' L', $edit['checks'][0]);
    $export = best($requests, function ($r) {
        if ($r['method'] !== 'GET' || !preg_match('~(?:export|csv)~i', $r['route'])
            || ($r['status'] !== 200 && !($r['status'] === null && isset($r['content'])))) return null;
        return (int)isset($r['content']) + (int)($r['status'] === 200);
    });
    $csv = '';
    if ($export) {
        $csv = $export['status'] ? checked($export) : 'GET ' . $export['route'] . ' L' . $export['line'];
        if (isset($export['content'])) $csv .= ', content assertion L' . $export['content'];
    }
    $lines = explode("\n", $source);
    $reopen = '';
    foreach ($requests as $r) {
        if ($r['method'] !== 'GET' || !$r['checks'] || empty($r['app'])) continue;
        $opens = $index->opens[$r['app']] ?? [];
        foreach ($opens as $n) {
            if ($n >= $r['line'] || $r['line'] - $n > 35) continue;
            $context = implode("\n",array_slice($lines, max(0, $n-4), 4));
            if (stripos($r['app'], 'mig') !== false || !preg_match('~(?:relaunch|reboot|re-?open|reload|restart)~i', $context)) continue;
            $reopen = 'App init L' . $n . ', GET ' . $r['route'] . ' L' . $r['line'] . ', ' . implode(' L', $r['checks'][0]);
            break 2;
        }
    }
    if ($pinned) {
        return [$pinned[1], $pinned[2], $pinned[3], $pinned[4], $pinned[5] ?? $update, $reopen, $csv, 'Reviewed case'];
    }
    $writes = array_filter($requests, fn($r) => in_array($r['method'], ['POST','PATCH','PUT'], true));
    $task = best($writes, function ($r) {
        if ($r['status'] < 200 || $r['status'] >= 300) return null;
        $fields = implode(' ', array_column($r['checks'], 0));
        $score = 8 * (int)(bool)$r['inputs'] + 6 * (int)str_contains($r['inputs'], '=') + 2 * (int)($r['method'] === 'POST');
        $score += 15 * (int)(bool)$fields + 4 * min(3, count($r['checks']));
        $score += 9 * (int)preg_match('/(?:_kg|_cents|_minutes|total|balance|status=|hours=|stock|quantity|count\()/', $fields);
        $score -= 13 * (int)preg_match('/(?:replay|flagged|_idempotent|^ok=|^success=)/i', $fields . $r['caption']);
        $score += 6 * (int)preg_match('/(?:core|acceptance|mandatory)/i', $r['caption']);
        return $score;
    });
    $bad = best($writes, function ($r) use ($task) {
        if (!in_array($r['status'], [400,403,404,409,412,422], true)) return null;
        $score = 6 * (int)in_array($r['status'], [409,422], true) + 8 * (int)(bool)$r['caption'];
        $score += 7 * (int)($r['route'] === ($task['route'] ?? null)) + 3 * (int)(bool)$r['checks'];
        $score += 5 * (int)preg_match('/(?:core|duplicate|overlap|conflict|exceed|invalid|insufficient)/i', $r['caption']);
        return $score;
    });
    $outcome = $action = $payload = $negative = '';
    if ($task) {
        $action = $task['method'] . ' ' . $task['route'] . ' L' . $task['line'];
        $payload = $task['inputs'];
        $outcome = $task['status'] . ' L' . $task['verified'];
        foreach (array_slice($task['checks'],0,3) as [$check,$n]) $outcome .= ', ' . $check . ' L' . $n;
        if (!$task['checks'] && $task['caption']) $outcome .= ' • ' . $task['caption'];
    }
    if ($bad) {
        $negative = checked($bad);
        if ($bad['caption']) $negative .= ' • ' . $bad['caption'];
        elseif ($bad['checks']) $negative .= ' • ' . implode(' L', $bad['checks'][0]);
        elseif ($bad['inputs']) $negative .= ' • ' . $bad['inputs'];
    }
    $review = [];
    if (!$task) $review[] = 'task';
    elseif (!$task['checks']) $review[] = 'status only';
    if ($task && (!$payload || $payload[0] === '$')) $review[] = 'inputs';
    if (!$bad || (!$bad['checks'] && !$bad['caption'])) $review[] = 'negative';
    return [$action, $payload, $outcome, $negative, $update, $reopen, $csv, $review ? 'Review ' . implode(', ', $review) : 'Static match'];
}

$rows = [];
foreach (array_merge(array_map(fn($i)=>sprintf('FL-%03d', $i),range(1,250)), ['DogWalking','FoodOrders']) as $code) {
    $file = $code . '/tests/acceptance.test.php';
    $path = $source . '/' . $file;
    $row = ['project'=>$code, 'slug'=>'', 'fixture'=>$file, 'sha256'=>''];
    $result = ['', '', '', '', '', '', '', 'Unavailable'];
    if (is_file($path) && !is_link($path) && realpath(dirname($path, 3)) === $source
        && !is_link(dirname($path, 2)) && !is_link(dirname($path))) {
        $meta = $source . '/' . $code . '/pack/pack.json';
        if (is_file($meta) && !is_link($meta) && !is_link(dirname($meta))) {
            $slug = json_decode(file_get_contents($meta), true)['slug'] ?? '';
            if (is_string($slug) && preg_match('/^[a-z0-9][a-z0-9-]+$/D', $slug)) $row['slug'] = $slug;
        }
        $body = file_get_contents($path);
        $row['sha256'] = hash('sha256', $body);
        $pinned = $reviewed[$code] ?? null;
        $stale = $pinned && !str_starts_with($row['sha256'], $pinned[0]);
        try {
            $index = new DomainIndex();
            (new NodeTraverser($index))->traverse($parser->parse($body) ?? []);
            $result = summarize($index, $body, $stale ? null : $pinned);
            $requestDatabase = inspectDispatch($index, $source . '/' . $code, $body, $stale ? null : $pinned);
            if ($stale) $result[7] = 'Review changed source';
        } catch (PhpParser\Error) {
            $result[7] = 'Review syntax';
        }
    }
    $row += array_combine(['task','inputs','expected','negative','update','reopen','export','source_review'], $result);
    $review = [];
    $row['request_database'] = $requestDatabase ?? '';
    if (!$row['slug']) $review[] = 'slug';
    if (!$row['update']) $review[] = 'edit';
    elseif (!str_contains($row['update'], ' • ') && ($stale || !isset($pinned[5]))) $review[] = 'edit result';
    if (!$row['reopen']) $review[] = 'reopen';
    if (!$row['export']) $review[] = 'export';
    elseif (!str_contains($row['export'], 'content assertion')) $review[] = 'export contents';
    $row['manual_review'] = implode(', ', $review);
    $rows[] = $row;
    unset($pinned, $requestDatabase);
}

$fp = fopen($docs . '/domain-fixtures.csv', 'wb');
fputcsv($fp,array_keys($rows[0]),',','"','');
foreach ($rows as $row) {
    fputcsv($fp,array_map(fn($s) => preg_match('/^\s*[=@+\-]/', $s) ? "'" . $s : $s,$row),',','"','');
}
fclose($fp);
$shape = [];
foreach (array_keys($rows[0]) as $key) $shape[$key] = count(array_filter(array_column($rows, $key)));
echo json_encode(['review'=>array_count_values(array_column($rows, 'source_review')),
    'evidence'=>$shape],JSON_THROW_ON_ERROR) . PHP_EOL;

function firstLine(array $lines, string $pattern): ?int
{
    foreach ($lines as $i=>$line) if (preg_match($pattern, trim($line))) return $i + 1;
    return null;
}

/**
 * A new app instance alone can retain the same PDO. Trace only the specific kit implementation
 * inspected here, with either a new database object or a cleared singleton before Db::shared().
 */
function inspectDispatch(DomainIndex $index, string $project, string $body, ?array $pinned): string
{
    if ($pinned && str_contains($body, "Db::shared('sqlite::memory:')")) return 'In-memory fixture';
    $lines = explode("\n", $body);
    foreach ($index->helpers as [$start, $end]) {
        $section = array_slice($lines, $start - 1, $end - $start + 1, true);
        $text = implode("\n", $section);
        if (!str_contains($text, '->handle(') || !str_contains($text, '$method')) continue;
        $build = firstLine($section,'~^\$app\s*=.*AppFactory::(?:create|build)\(~');
        if (!$build) continue;
        $backend = $project . '/source/backend';
        $factory = $backend . '/src/AppFactory.php';
        $db = $backend . '/vendor/softn-kit/Db.php';
        foreach ([$factory,$db] as $file) {
            $resolved = realpath($file);
            if (!$resolved || !is_file($file) || is_link($file) || !str_starts_with($resolved, realpath($project) . DIRECTORY_SEPARATOR)) return '';
        }
        if (hash_file('sha256', $db) !== '648ad94e0d333fe03c556c4832288f7e3d0d2b0a031098808bc914d658ad8681') return 'Review changed database kit';
        $app = file($factory);
        $direct = firstLine($app, '~new Db\(\$dsn\)~');
        $shared = firstLine($app, '~Db::shared\(\)~');
        $reset = firstLine($app, '~Db::resetShared\(\)~');
        $before = firstLine($section, '~Db::resetShared\(\)~');
        $path = firstLine($lines, '~^\$dbPath\s*=.+(?:\.db|\.sqlite)~');
        $arg = str_contains($lines[$build-1], '$dbPath');
        $evidence = 'Helper L' . $build;
        if (!$path || !str_contains($text, '$dbPath')) return $evidence . ', connection unverified';
        if ($direct && $arg) $evidence .= ', new Db factory L' . $direct;
        elseif ($shared && $before && $before < $build && str_contains($text, 'SOFTN_DB_PATH')) {
            $evidence .= ', reset L' . $before . ', shared factory L' . $shared;
        } elseif ($shared && $reset && $reset < $shared && $arg) {
            $evidence .= ', factory reset L' . $reset . ', shared L' . $shared;
        } else return $evidence . ', connection unverified';
        $evidence .= ', file L' . $path;
        if ($pinned && basename($project) === 'FL-115') return $evidence . ', POST L238, pile GET L130 via L252-253, balances L254-256';
        if ($pinned && basename($project) === 'FL-149') return $evidence . ', reservation L316, subsequent conflict L341-342';
        $additional = [
            'FL-075'=>['fc3ea6d94672d290','customer created L241-249, replay returns same ID L253-262'],
            'FL-132'=>['9458928f16517cf6','client created L234-242, duplicate client code rejected L265'],
            'FL-140'=>['a0d8dc3365332912','exhibitor created L228-242, GET returns same exhibitor ID L662-665'],
            'FL-150'=>['0aeae46f6ed5e90c','party code L225, duplicate rejected L258'],
        ];
        $extra = $additional[basename($project)] ?? null;
        if ($extra && str_starts_with(hash('sha256', $body), $extra[0])) return $evidence . ', ' . $extra[1];
        // Show two calls on the same path variable. No assumption of a matching record or ID.
        $writes = [];
        foreach ($index->requests as $r) {
            if ($r['scope'] || $r['app'] !== 'dbPath' || $r['line'] <= $path || !business($r)) continue;
            $key = $r['helper'] . '/' . explode('/', $r['route'])[0];
            if (in_array($r['method'], ['POST','PATCH','PUT'], true) && $r['status'] >= 200 && $r['status'] < 300) {
                $writes[$key] = $r;
            } elseif ($r['method'] === 'GET' && $r['checks'] && isset($writes[$key])) {
                $w = $writes[$key];
                return $evidence . ', ' . $w['method'] . ' L' . $w['line'] . ', GET L' . $r['line'] . ', check L' . $r['checks'][0][1];
            }
        }
        return $evidence;
    }
    return '';
}
