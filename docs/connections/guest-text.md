# Hall session titles in the PHP guest

FormLogic keeps titles for C102, C223 and C333 to printable ASCII, 1–160 characters. The [hall adapter](../../formlogic/backend/src/Services/Workspace/HallSession.php) rejects unsupported text with `hall_title` before it opens a session. This protects the exact comparison between the approved title and the stored booking. Existing titles remain unchanged.

## Evidence

A disposable FormLogic installation used [FL-188 v1.1.0, schema 3](schemas/FL-188.json) and [ZIPP v0.0.50](../../formlogic/backend/resources/softn-native/provenance.json), revision `b23bfba9d31c5bf7e9259a56fd26bde795ad6e9c`. The guest accepted a JSON-escaped `Café`. The creation response and a later guest read both returned `Café`. Host PDO read `CafÃ©` from the same row. SQLite's own `hex(title)` confirmed the bytes persisted by the guest.

| Input | Correct UTF-8 from host PDO | SQLite bytes after guest POST |
|---|---|---|
| Café | `436166C3A9` | `436166C383C2A9` |
| 日本 | `E697A5E69CAC` | `C3A6C297C2A5C3A6C29CC2AC` |
| Āēī | `C480C493C4AB` | `C384C280C384C293C384C2AB` |
| Literal Ã© | `C383C2A9` | `C383C283C382C2A9` |
| 🐕 | `F09F9095` | `C3B0C29FC290C295` |

The opposite direction also fails. After direct PDO wrote valid UTF-8 for `Café` in the disposable database, the guest displayed `Caf�`. A title containing literal `Ã©` came back as `é`. A conversion based on text appearance could damage intentional content.

## Cause and release checks

ZIPP's PHP runtime represents byte strings using one Latin-1 code unit per byte. At the pinned revision, `crates/zipp-vm/src/lang/php/runtime/db.js` passes `rt.toStr(d)` through `encodePhpParam` and returns `String(v)` for text in `decodeSqlVal`. The [SoftN SQLite bridge](../../formlogic/backend/resources/softn-native/container-backend.mjs) treats bound strings as Unicode. UTF-8 bytes for é reach the SQL driver as separate characters U+00C3 and U+00A9. The driver encodes each character again.

A private experiment changed only the PHP SQL bridge in a disposable copy of the JavaScript host. Decoding bound text once before SQLite and packing returned text back into PHP bytes preserved all five values in both directions. The shipped runtime and binaries remain unchanged. A general change needs a versioned upstream text contract, tests for binary values and invalid UTF-8, and a migration plan for older databases that may contain both representations. Before lifting the guard, verify exact stored bytes, guest reads, host reads and receipt replay with the target runtime.

## Reproduce locally

Use a private staged catalogue with the reviewed FL-188 pack and the prerequisites from [the workspace test harness](../../scripts/test-workspace.py). Save the following temporary probe in `.git/workspace/HallTextProbeTest.php` at the repository root. It installs an isolated synthetic hall and writes only to the test database.

```php
<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

require_once getcwd().'/tests/Integration/SpecialistFixture.php';
require_once getcwd().'/tests/Integration/SyntheticGuestRows.php';

final class HallTextProbeTest extends \PHPUnit\Framework\TestCase
{
    use SpecialistFixture, SyntheticGuestRows;

    public function testGuestText(): void
    {
        $app=$this->install('188');
        $this->seed($app,"UPDATE settings SET setup_completed=1,hall_name='Site A'");
        $this->populate($app,[
            'spaces'=>['status'=>'active','space_code'=>'STUDIO-1'],
            'groups'=>['status'=>'active','group_code'=>'GROUP-01','contact_name'=>'PRIVATE'],
        ]);
        $title="Caf\u{00E9}";
        $posted=$this->api($app,'/api/sessions',[
            'session_code'=>'TEXT-1','group_id'=>'1','space_id'=>'1','title'=>$title,
            'session_date'=>'2090-01-03','start_time'=>'09:00','end_time'=>'10:00',
        ])['session'];
        $bytes=fn()=>$this->native->withDatabase($app,static fn(\PDO $db)=>
            $db->query("SELECT hex(title) FROM sessions WHERE session_code='TEXT-1'")->fetchColumn(),true);
        $read=fn()=>$this->api($app,'/api/sessions/'.$posted['id'])['session']['title'];
        $guest=[$posted['title'],$bytes(),$read()];
        $this->seed($app,"UPDATE sessions SET title=? WHERE session_code='TEXT-1'",[$title]);
        fwrite(STDERR,json_encode([$guest,[$bytes(),$read()]],JSON_THROW_ON_ERROR)."\n");
    }
}
```

Run from the repository root in PowerShell.

```powershell
$env:FORMLOGIC_NODE_BIN = (Get-Command node.exe).Source
$env:FORMLOGIC_SPECIALIST_PROJECTS = '1'
python scripts/test-workspace.py --projects .git/workspace/staged ../../.git/workspace/HallTextProbeTest.php
```

The first array reports the guest POST response, stored bytes and guest GET response. The second reports the stored bytes and guest GET after the direct PDO control write. This diagnostic prints observations. The [regular integration test](../../formlogic/backend/tests/Integration/HallSessionTest.php) separately checks that the FormLogic guard refuses the affected title.

Observed diagnostic output on the shipped runtime follows.

```json
[["Caf\u00e9","436166C383C2A9","Caf\u00e9"],["436166C3A9","Caf\ufffd"]]
```
