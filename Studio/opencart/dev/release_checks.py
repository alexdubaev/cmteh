"""Acceptance checks for a disposable, loopback-only OpenCart runtime."""

import hashlib
import base64
from email import policy
from email.parser import BytesParser
import html
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import subprocess
import sys
from urllib.parse import parse_qs, urlencode, urlsplit
from urllib.request import Request
from uuid import uuid4
from zipfile import ZipFile

from runtime import LocalOpenCart

ROOT = Path(__file__).resolve().parents[1]
CONFIG = "/var/www/html/config.php"
CATALOG = "extension/cmteh/module/cmteh_catalog"
LEADS = "extension/cmteh/module/cmteh_leads"
MODULE = "extension/cmteh/module/cmteh"
FORM = "application/x-www-form-urlencoded"
PAGES = ("home", "catalog", "product", "request", "brands", "articles")
WIDTHS = (1440, 1024, 390)


def editor_revision(session, path):
    status, body = session.request(path)
    match = re.search(r'name="record_revision" value="([0-9a-f]{64})"', body)
    require(status == 200 and match is not None, "The live catalog editor did not render its record revision.")
    return match.group(1)


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


INSTALLED_SUITES = {
    "seed-cleanup-integration.php": ["system/Database.php", "system/SeedCleanup.php"],
    "admin-business-integration.php": ["system/Lead.php", "system/Quote.php", "system/AdminBusiness.php"],
    "inventory-integration.php": ["system/Database.php", "system/CatalogSchema.php", "system/InventoryException.php",
                                  "system/InventoryInput.php", "system/InventorySchema.php", "system/Inventory.php"],
    "native-inventory-integration.php": ["system/Database.php", "system/InventoryException.php", "system/InventoryInput.php",
                                         "system/InventorySchema.php", "system/Inventory.php", "system/InventoryNativeGuard.php",
                                         "system/CatalogInput.php", "system/CatalogWrites.php", "system/CatalogImport.php",
                                         "system/CatalogAdmin.php", "system/NativeCatalog.php",
                                         "admin/controller/event/cmteh_catalog.php", "admin/controller/module/cmteh.php",
                                         "admin/model/catalog/inventory_guard.php", "catalog/controller/event/cmteh_inventory.php",
                                         "catalog/model/catalog/inventory_guard.php", "catalog/model/checkout/inventory_guard.php",
                                         "catalog/view/assets/inventory-native-admin.js"],
    "inventory-import-integration.php": ["system/Database.php", "system/CatalogSchema.php", "system/InventoryException.php",
                                         "system/InventoryInput.php", "system/InventorySchema.php", "system/Inventory.php",
                                         "system/InventoryImport.php"],
    "lead-integration.php": ["system/Database.php", "system/CatalogSchema.php", "system/InventoryException.php",
                             "system/InventoryInput.php", "system/InventorySchema.php", "system/Inventory.php",
                             "system/InventoryImport.php", "system/Lead.php", "system/LeadInput.php",
                             "system/LeadOutbox.php", "system/LeadMail.php"],
    "warehouse-offers-integration.php": ["system/Database.php", "system/Catalog.php", "system/CatalogSchema.php",
                                         "system/CatalogInput.php", "system/CatalogWrites.php", "system/CatalogAdmin.php",
                                         "system/InventoryException.php", "system/InventoryInput.php", "system/InventorySchema.php",
                                         "system/Inventory.php", "system/Lead.php", "system/LeadInput.php"],
    "inventory-recovery-integration.php": ["system/Database.php", "system/Catalog.php", "system/CatalogSchema.php",
                               "system/CatalogInput.php", "system/CatalogWrites.php", "system/CatalogAdmin.php",
                               "system/InventoryException.php", "system/InventoryInput.php", "system/InventorySchema.php",
                               "system/Inventory.php", "system/Lead.php", "system/LeadInput.php"],
}
INSTALLED_SUITE_FIXTURES = {"lead-integration.php": ["fixtures/demo.ndjson"]}

# These two release-critical suites must resolve their relative imports to the
# installed candidate, not the checkout mounted at /workspace. Fail closed on
# missing members, changed bytes and links outside the fixed installed roots.
INSTALLED_SUITE_GUARD = r'''
$spec=json_decode(base64_decode($argv[1],true),true,512,JSON_THROW_ON_ERROR);
$root='/var/www/html/extension/cmteh'; $private='/var/www/cmteh-verification';
if(realpath($root)!==$root || is_link($root) || is_link($root.'/system')) throw new RuntimeException('Installed extension path mismatch');
if(!is_dir($private) && !mkdir($private,0700)) throw new RuntimeException('Private verifier directory unavailable');
if(realpath($private)!==$private || is_link($private)) throw new RuntimeException('Private verifier path mismatch');
$test=$private.'/tests/'.$spec['name'];
if(!preg_match('/^[a-z][a-z0-9-]*-integration\.php$/D',$spec['name'])) throw new RuntimeException('Unknown installed suite');
if($spec['test_path']!==$test) throw new RuntimeException('Private test source path mismatch');
foreach($spec['members'] as $member=>$expected) {
    if(!preg_match('~^(?:system|admin/controller/event|admin/controller/module|admin/model/catalog|catalog/controller/event|catalog/model/catalog|catalog/model/checkout|catalog/view/assets)/[A-Za-z0-9_.-]+\.(?:php|js|json)$~D',$member)) throw new RuntimeException('Unsafe candidate member');
    $path=$root.'/'.$member;
    if(!is_file($path) || is_link($path) || realpath($path)!==$path || !hash_equals($expected,hash_file('sha256',$path))) throw new RuntimeException('Installed candidate member mismatch: '.$member);
}
$source='/workspace/tests/'.$spec['name'];
if(!is_file($source) || is_link($source) || realpath($source)!==$source || !hash_equals($spec['test_sha256'],hash_file('sha256',$source))) throw new RuntimeException('Workspace test input mismatch');
if(!is_dir($private.'/tests') && !mkdir($private.'/tests',0700)) throw new RuntimeException('Private tests unavailable');
if(realpath($private.'/tests')!==$private.'/tests' || is_link($private.'/tests')) throw new RuntimeException('Private test directory mismatch');
$extension=$private.'/extension';
if(!file_exists($extension) && !is_link($extension) && !symlink('/var/www/html/extension',$extension)) throw new RuntimeException('Installed dependency link unavailable');
if(!is_link($extension) || readlink($extension)!=='/var/www/html/extension' || realpath($extension)!=='/var/www/html/extension') throw new RuntimeException('Installed dependency link mismatch');
if(is_link($test)) throw new RuntimeException('Private test cannot be a symlink');
if(!file_exists($test) && !copy($source,$test)) throw new RuntimeException('Exact private test copy unavailable');
if(!is_file($test) || realpath($test)!==$test || !hash_equals($spec['test_sha256'],hash_file('sha256',$test))) throw new RuntimeException('Private test bytes mismatch');
if(!is_dir($private.'/fixtures') && !mkdir($private.'/fixtures',0700)) throw new RuntimeException('Private fixture directory unavailable');
if(realpath($private.'/fixtures')!==$private.'/fixtures' || is_link($private.'/fixtures')) throw new RuntimeException('Private fixture directory mismatch');
foreach($spec['fixtures'] as $fixture=>$details) {
    if(!preg_match('~^fixtures/[A-Za-z0-9_.-]+$~D',$fixture)) throw new RuntimeException('Unsafe fixture member');
    $fixtureSource='/workspace/'.$fixture; $fixturePath=$private.'/'.$fixture;
    if($details['private_path']!==$fixturePath || !is_file($fixtureSource) || is_link($fixtureSource)
        || realpath($fixtureSource)!==$fixtureSource || !hash_equals($details['sha256'],hash_file('sha256',$fixtureSource))) throw new RuntimeException('Workspace fixture input mismatch');
    if(is_link($fixturePath) || (!file_exists($fixturePath) && !copy($fixtureSource,$fixturePath))
        || !is_file($fixturePath) || realpath($fixturePath)!==$fixturePath || !hash_equals($details['sha256'],hash_file('sha256',$fixturePath))) throw new RuntimeException('Private fixture bytes mismatch');
}
foreach($spec['entries'] as $entry) if(str_starts_with($entry,'system/')) require_once $root.'/'.$entry;
$classes=[];
foreach(array_merge(get_declared_classes(),get_declared_traits()) as $class) {
    if(!str_starts_with($class,'Cmteh\\')) continue;
    $path=realpath((new ReflectionClass($class))->getFileName());
    if(!is_string($path) || !str_starts_with($path,$root.'/system/')) throw new RuntimeException('Reflected class source path mismatch');
    $member=substr($path,strlen($root)+1);
    if(!isset($spec['members'][$member]) || !hash_equals($spec['members'][$member],hash_file('sha256',$path))) throw new RuntimeException('Reflected class source hash mismatch');
    $classes[$class]=['path'=>$path,'sha256'=>hash_file('sha256',$path)];
}
echo json_encode(['suite'=>$spec['name'],'test_path'=>$test,'test_sha256'=>$spec['test_sha256'],'candidate_sha256'=>$spec['candidate_sha256'],'classes'=>$classes,'members'=>$spec['members']],JSON_THROW_ON_ERROR);
'''


def installed_suite_spec(runtime, name):
    require(name in INSTALLED_SUITES, "Unknown installed candidate suite.")
    candidate = runtime.directory / "cmteh.ocmod.zip"
    require(candidate.is_file() and not candidate.is_symlink(), "Exact candidate archive is unavailable.")
    with ZipFile(candidate) as archive:
        names = archive.namelist()
        require(len(names) == len(set(names)), "Duplicate candidate member.")
        members = {member: hashlib.sha256(archive.read(member)).hexdigest() for member in names
                   if re.fullmatch(r"(?:system|admin/controller/event|admin/controller/module|admin/model/catalog|catalog/controller/event|catalog/model/catalog|catalog/model/checkout|catalog/view/assets)/[A-Za-z0-9_.-]+\.(?:php|js|json)", member)}
    require(all(entry in members for entry in INSTALLED_SUITES[name])
            and "system/seed-cleanup.json" in members, "Required installed candidate members are missing.")
    test = ROOT / "tests" / name
    require(test.is_file() and not test.is_symlink(), "Exact suite input is unavailable.")
    fixtures = {}
    for fixture in INSTALLED_SUITE_FIXTURES.get(name, []):
        source = ROOT / fixture
        require(source.is_file() and not source.is_symlink(), "Exact installed-suite fixture is unavailable.")
        fixtures[fixture] = {"sha256": hashlib.sha256(source.read_bytes()).hexdigest(),
                             "private_path": "/var/www/cmteh-verification/" + fixture}
    return {"name": name, "entries": INSTALLED_SUITES[name], "members": members,
            "candidate_sha256": hashlib.sha256(candidate.read_bytes()).hexdigest(),
            "test_path": "/var/www/cmteh-verification/tests/" + name,
            "test_sha256": hashlib.sha256(test.read_bytes()).hexdigest(), "fixtures": fixtures}


def installed_suite_guard(runtime, spec):
    payload = base64.b64encode(json.dumps(spec).encode()).decode("ascii")
    return json.loads(runtime.docker("exec", "-T", "web", "php", "-r", INSTALLED_SUITE_GUARD,
                                     payload, capture=True).stdout)


def installed_suite_guard_rejects(runtime, spec, expected_error):
    payload = base64.b64encode(json.dumps(spec).encode()).decode("ascii")
    try:
        runtime.docker("exec", "-T", "web", "php", "-r", INSTALLED_SUITE_GUARD,
                       payload, capture=True)
    except subprocess.CalledProcessError as error:
        require(expected_error in (error.stderr or "") + (error.stdout or ""),
                "The installed-suite guard rejected an invalid fixture for an unexpected reason.")
        return
    raise RuntimeError("The installed-suite guard accepted an invalid fixture.")


def installed_suite_negative_checks(runtime, spec):
    bad_hash = json.loads(json.dumps(spec))
    first = next(iter(bad_hash["members"]))
    bad_hash["members"][first] = "0" * 64
    installed_suite_guard_rejects(runtime, bad_hash, "Installed candidate member mismatch")

    escaped_test = json.loads(json.dumps(spec))
    escaped_test["test_path"] = "/workspace/tests/" + spec["name"]
    installed_suite_guard_rejects(runtime, escaped_test, "Private test source path mismatch")
    print("PASS installed-suite guard rejects wrong dependency hashes and workspace test paths", flush=True)


def installed_browser_fixture(runtime, relative):
    require(relative == "browser/inventory-import-fixture.php", "Unknown installed browser fixture.")
    source = ROOT / "tests" / relative
    require(source.is_file() and not source.is_symlink(), "Exact browser fixture source is unavailable.")
    digest = hashlib.sha256(source.read_bytes()).hexdigest()
    payload = base64.b64encode(json.dumps({"sha256": digest}).encode()).decode("ascii")
    script = r'''$spec=json_decode(base64_decode($argv[1],true),true,32,JSON_THROW_ON_ERROR);
$workspace='/workspace/tests/browser/inventory-import-fixture.php';
$root='/var/www/cmteh-verification'; $directory=$root.'/tests/browser'; $target=$directory.'/inventory-import-fixture.php';
if(realpath('/var/www/cmteh-verification')!==$root || is_link($root)) throw new RuntimeException('Private browser fixture root mismatch');
if(!is_dir($directory) && !mkdir($directory,0700,true)) throw new RuntimeException('Private browser fixture directory unavailable');
if(realpath($directory)!==$directory || is_link($directory) || is_link($workspace) || realpath($workspace)!==$workspace
   || !is_file($workspace) || !hash_equals($spec['sha256'],hash_file('sha256',$workspace))) throw new RuntimeException('Workspace browser fixture mismatch');
if(is_link($target) || (!file_exists($target) && !copy($workspace,$target)) || !is_file($target)
   || realpath($target)!==$target || !hash_equals($spec['sha256'],hash_file('sha256',$target))) throw new RuntimeException('Private browser fixture bytes mismatch');
echo json_encode(['path'=>$target,'sha256'=>$spec['sha256']],JSON_THROW_ON_ERROR);'''
    receipt = json.loads(runtime.docker("exec", "-T", "web", "php", "-r", script, payload, capture=True).stdout)
    require(receipt == {"path": "/var/www/cmteh-verification/tests/browser/inventory-import-fixture.php",
                        "sha256": digest}, "The private browser fixture receipt did not match source bytes.")
    return digest


def inventory_browser_acceptance(runtime, tooling):
    # Both browser journeys use installed-candidate service receipts and private PHP fixtures.
    proofs = {}
    for name in ("inventory-import-integration.php", "warehouse-offers-integration.php"):
        spec = installed_suite_spec(runtime, name)
        proofs[name] = installed_suite_guard(runtime, spec)
    import_fixture_hash = installed_browser_fixture(runtime, "browser/inventory-import-fixture.php")
    scripts = ("inventory-import-happy.mjs", "warehouse-offers.mjs")
    script_paths = {name: ROOT / "tests" / "browser" / name for name in scripts}
    require(all(path.is_file() and not path.is_symlink() for path in script_paths.values()),
            "Warehouse browser test source must be a regular workspace file.")
    hashes = {name: sha256(path) for name, path in script_paths.items()}
    env = os.environ | {
        "CMTEH_BROWSER_BASE": runtime.origin,
        "CMTEH_BROWSER_TOOLING": str(tooling),
        "CMTEH_WAREHOUSE_RUNTIME": str(runtime.directory),
        "CMTEH_BROWSER_IMPORT_FIXTURE": "/var/www/cmteh-verification/tests/browser/inventory-import-fixture.php",
        "CMTEH_BROWSER_WAREHOUSE_FIXTURE": "/var/www/cmteh-verification/tests/warehouse-offers-integration.php",
    }
    for name in scripts:
        subprocess.run(["node", str(ROOT / "tests" / "browser" / name)], cwd=ROOT.parent, env=env, check=True)
        require(script_paths[name].is_file() and not script_paths[name].is_symlink()
                and sha256(script_paths[name]) == hashes[name],
                "A warehouse browser test source changed during execution.")
        for suite, proof in proofs.items():
            require(installed_suite_guard(runtime, installed_suite_spec(runtime, suite)) == proof,
                    "An installed warehouse browser fixture changed during execution.")
    require(sha256(ROOT / "tests" / "browser" / "inventory-import-fixture.php") == import_fixture_hash,
            "The warehouse import browser fixture changed during execution.")
    require(installed_browser_fixture(runtime, "browser/inventory-import-fixture.php") == import_fixture_hash,
            "The private warehouse import browser fixture changed during execution.")
    print("PASS installed-candidate XLSX import/admin reserve and warehouse A+B/cart/stale/lost-ack browser journeys", flush=True)


def run_php_suite(runtime, name):
    if name not in INSTALLED_SUITES:
        runtime.docker("exec", "-T", "web", "php", "/workspace/tests/" + name)
        return
    spec = installed_suite_spec(runtime, name)
    if name == "inventory-integration.php":
        installed_suite_negative_checks(runtime, spec)
    proof = installed_suite_guard(runtime, spec)
    try:
        result = runtime.docker("exec", "-T", "web", "php", spec["test_path"], capture=True)
    except subprocess.CalledProcessError as error:
        print(re.sub(r'user_token=[^&\s"<>]+', 'user_token=[REDACTED]', (error.stdout or "") + (error.stderr or "")))
        raise
    require(installed_suite_guard(runtime, spec) == proof, "Installed candidate changed during the suite.")
    print(result.stdout, end="", flush=True)
    evidence = runtime.directory / "evidence"
    evidence.mkdir(exist_ok=True)
    proof["result"] = "PASS"
    proof["pass_lines"] = sum(line.startswith("PASS") and not line.startswith("PASS cleanup integration ")
                              for line in result.stdout.splitlines())
    (evidence / (name.removesuffix(".php") + "-installed.json")).write_text(
        json.dumps(proof, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    print(f"PASS installed candidate suite: {name}; {proof['pass_lines']} assertions; reflected installed sources match archive", flush=True)


def inventory_migration(runtime):
    php = r'''require '/var/www/html/config.php';
require_once DIR_EXTENSION.'cmteh/system/Database.php';
$pdo=Cmteh\Database::connectFromOpenCart();
function inventory_migration_state(PDO $pdo): array {
    $expected=['cmteh_inventory_delete_batch','cmteh_inventory_native_form','cmteh_inventory_order_guard',
      'cmteh_inventory_native_addProduct','cmteh_inventory_native_editProduct','cmteh_inventory_native_copyProduct',
      'cmteh_inventory_native_deleteProduct','cmteh_inventory_native_addVariant','cmteh_inventory_native_editVariant',
      'cmteh_inventory_native_addOptionValue','cmteh_inventory_native_editQuantity','cmteh_inventory_native_editOptionQuantity'];
    $legacyRewrite=['cmteh_admin_menu','cmteh_admin_header','cmteh_admin_dashboard','cmteh_admin_marketing','cmteh_admin_language',
      'cmteh_admin_photo_upload','cmteh_admin_photo_product','cmteh_admin_photo_name_upload',
      'cmteh_admin_photo_name_folder','cmteh_admin_photo_name_product','cmteh_admin_photo_name_category','cmteh_admin_photo_name_brand'];
    $marks=implode(',',array_fill(0,count($expected), '?'));
    $q=$pdo->prepare('SELECT COUNT(DISTINCT code) FROM `'.DB_PREFIX.'event` WHERE code IN ('.$marks.')'); $q->execute($expected);
    $ownedEvents=$pdo->prepare('SELECT event_id,code,description,`trigger`,action,status,sort_order FROM `'.DB_PREFIX.'event` WHERE code IN ('.$marks.') ORDER BY code');
    $ownedEvents->execute($expected);
    $tables=$pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN (?,?)');
    $tables->execute([DB_PREFIX.'cmteh_inventory_schema',DB_PREFIX.'cmteh_inventory_import_preview']);
    $groups=$pdo->query('SELECT user_group_id,name,permission FROM `'.DB_PREFIX.'user_group` ORDER BY user_group_id')->fetchAll(PDO::FETCH_ASSOC);
    $excluded=array_merge($expected,$legacyRewrite); $excludeMarks=implode(',',array_fill(0,count($excluded), '?'));
    $events=$pdo->prepare('SELECT event_id,code,description,`trigger`,action,status,sort_order FROM `'.DB_PREFIX.'event` WHERE code NOT IN ('.$excludeMarks.') ORDER BY event_id');
    $events->execute($excluded);
    return ['schemas'=>(int)$tables->fetchColumn(),'hooks'=>(int)$q->fetchColumn(),
      'inventory_events'=>hash('sha256',json_encode($ownedEvents->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR)),
      'groups'=>hash('sha256',json_encode($groups,JSON_THROW_ON_ERROR)),
      'other_events'=>hash('sha256',json_encode($events->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR))];
}
$state=inventory_migration_state($pdo);
if($state['schemas']!==2 || $state['hooks']!==12) throw new RuntimeException('Fresh authorized module install did not leave both inventory schemas and all twelve hooks.');
echo json_encode($state,JSON_THROW_ON_ERROR);'''
    before = json.loads(runtime.docker("exec", "-T", "web", "php", "-r", php, capture=True).stdout)
    runtime.login((runtime.directory / "admin-password").read_text(encoding="ascii").strip())
    try:
        response = runtime.request_json(runtime.action(MODULE + ".upgrade"), b"")
        require(response.get("success"), "The authorized repeat module migration did not complete.")
    finally:
        runtime.logout()
    after = json.loads(runtime.docker("exec", "-T", "web", "php", "-r", php, capture=True).stdout)
    require(after["schemas"] == 2 and after["hooks"] == 12,
            "The repeat module migration did not preserve both inventory schemas and twelve hooks.")
    require(after["inventory_events"] == before["inventory_events"],
            "The repeat module upgrade rewrote or duplicated one of the twelve inventory hooks.")
    require(after["groups"] == before["groups"], "The module upgrade changed existing user-group permissions.")
    require(after["other_events"] == before["other_events"], "The module upgrade rewrote an unrelated event row.")
    print("PASS fresh module install and repeat upgrade keep both schemas/12 hooks without autogrants or unrelated event rewrites", flush=True)


def inventory_recovery_fixture(runtime, mode, token):
    spec = installed_suite_spec(runtime, "inventory-recovery-integration.php")
    before = installed_suite_guard(runtime, spec)
    result = runtime.docker("exec", "-T", "web", "php", spec["test_path"], mode, token, capture=True)
    require(installed_suite_guard(runtime, spec) == before, "Installed recovery fixture sources changed during execution.")
    rows = [line for line in result.stdout.splitlines() if line.startswith("{")]
    require(rows, "The installed recovery fixture returned no structured receipt.")
    return json.loads(rows[-1])


def lint(runtime):
    runtime.docker(
        "exec", "-T", "web", "bash", "-o", "pipefail", "-ec",
        "find /workspace -name '*.php' -type f -print0 | xargs -0 -n1 php -l | "
        "awk '/^No syntax errors detected/ { good++; next } { print; bad++ } "
        "END { print good+0, \"PHP files linted\"; exit (bad > 0 || good == 0) }'",
    )


def import_fixture(runtime, source, expected_added, key, expected_updated=0):
    command = ["exec", "-T", "web", "php", "/workspace/bin/import-catalog.php",
               "--config=" + CONFIG, "--input=" + source]
    preview = json.loads(runtime.docker(*command, "--preview", capture=True).stdout)
    require(preview.get("errors") == 0 and preview.get("added") == expected_added
            and preview.get("updated") == expected_updated,
            "The clean-catalog import preview did not match the expected input.")
    checksum = preview.get("sha256", "")
    require(isinstance(checksum, str) and re.fullmatch(r"[0-9a-f]{64}", checksum),
            "The import preview did not produce a SHA-256.")
    applied = json.loads(runtime.docker(
        *command, "--apply", "--confirm=" + checksum, "--run-key=" + key, capture=True,
    ).stdout)
    require(applied.get("errors") == 0 and applied.get("added") == expected_added
            and applied.get("updated") == expected_updated,
            "The catalog import did not apply the entire confirmed fixture.")
    print(f"PASS: catalog preview and confirmed import ({expected_added} added, {expected_updated} updated)", flush=True)
    return {"preview": preview, "applied": applied}


def admin_post(session, route, fields):
    return session.request_json(session.action(route), urlencode(fields, doseq=True).encode("ascii"), FORM)


def create_role(admin, label, access, modify, *, password_file=None):
    group = admin_post(admin, "user/user_permission.save", {
        "name": label + " gate " + uuid4().hex[:6],
        "permission[access][]": access,
        "permission[modify][]": modify,
    })
    require(group.get("success") and int(group.get("user_group_id", 0)) > 0,
            "OpenCart did not create the test permission group.")
    username = "gate-" + uuid4().hex[:12]
    password = secrets.token_hex(12)
    created = admin_post(admin, "user/user.save", {
        "username": username, "firstname": "Gate", "lastname": "Test",
        "email": username + "@example.test", "password": password, "confirm": password,
        "user_group_id": group["user_group_id"], "status": "1",
    })
    require(created.get("success"), "OpenCart did not create the test user.")
    if password_file is not None:
        password_file.write_text(password + "\n", encoding="ascii")
        password_file.chmod(0o600)

    session = LocalOpenCart(admin.directory, admin.port)
    code, page = session.request(session.action("common/login"))
    login = re.search(r'<form id="form-login" action="([^"]+)"', page)
    require(code == 200 and login, "OpenCart did not show the native login.")
    body = urlencode({"username": username, "password": password}).encode("ascii")
    result = session.request_json(login[1], body, FORM)
    tokens = parse_qs(urlsplit(html.unescape(result.get("redirect", ""))).query).get("user_token", [])
    require(len(tokens) == 1 and re.fullmatch(r"[A-Za-z0-9]+", tokens[0]),
            "OpenCart did not establish an authenticated test-role session.")
    session.token = tokens[0]
    session.username = username
    return session


def submit_lead(runtime, label):
    body = json.dumps({
        "request_key": str(uuid4()), "name": "Release test " + label,
        "email": "release@example.test", "message": "Synthetic release acceptance",
        "page_url": runtime.origin + "/request",
        "request_items": [{"article": "0000550380", "quantity": 3}],
        "consent": True,
    }).encode("utf-8")
    request = Request(runtime.origin + "/api/lead", body, {
        "Content-Type": "application/json", "Origin": runtime.origin,
    })
    with runtime.http.open(request, timeout=15) as response:
        require(response.status == 200, "The application did not acknowledge the synthetic lead.")
        result = json.load(response)
    lead_id = result.get("id", "")
    require(isinstance(lead_id, str) and re.fullmatch(r"[0-9a-f-]{36}", lead_id)
            and result.get("replayed") is False, "Lead acknowledgement is invalid.")
    return lead_id


def lead_visible(manager, lead_id):
    code, page = manager.request(manager.action(LEADS, id=lead_id))
    require(code == 200 and lead_id in page and "0000550380" in page and "В очереди" in page,
            "The manager could not read the accepted lead, its items and notification status.")


def quote_acceptance(runtime, package):
    try:
        _quote_acceptance(runtime, package)
    except (ValueError, OSError) as exc:
        # Native URLs contain session tokens: never propagate transport URLs to logs.
        raise RuntimeError("Quote acceptance transport failed (" + type(exc).__name__ + ").") from None


def _quote_acceptance(runtime, package):
    """Real native ACL, immutable MIME and the CLI bytes extracted from the candidate."""
    original = b"%PDF-1.4\n% Synthetic private quote\n1 0 obj\n<<>>\nendobj\n%%EOF\n"
    filename = "Потребность № 01.pdf"
    payload = {"request_key": str(uuid4()), "name": "<Quote> Example", "email": "quote@example.test",
               "message": "Первая строка\nВторая строка", "input_kind": "file",
               "file": {"filename": filename, "data_base64": base64.b64encode(original).decode("ascii")},
               "consent": True}
    code, body = runtime.request("/api/quote", json.dumps(payload).encode(), "application/json")
    result = json.loads(body)
    import re
    require(code == 200 and result.get("replayed") is False and set(result) == {"id", "replayed", "number"}
            and re.fullmatch(r"СМТ-[1-9][0-9]*", result["number"]),
            "Public quote API did not persist a private original.")
    quote_id = result["id"]
    code, body = runtime.request("/api/quote", json.dumps(payload).encode(), "application/json")
    require(code == 200 and json.loads(body) == {"id": quote_id, "replayed": True, "number": result["number"]}, "HTTP quote replay changed identity.")
    text_original = "001A;2\r\nУплотнение;3\n002;4 "
    text = {"request_key": str(uuid4()), "name": "Quote text", "phone": "+70000000000",
            "input_kind": "text", "list_text": text_original, "consent": True}
    text_payload = json.dumps(text).encode()
    code, body = runtime.request("/api/quote", text_payload, "application/json")
    text_saved = json.loads(body)
    require(code == 200 and text_saved.get("replayed") is False, "HTTP text quote was not accepted.")
    require(re.fullmatch(r"СМТ-[1-9][0-9]*", text_saved["number"]) and text_saved["number"] != result["number"],
            "Expected a distinct receipt number for the text request without email.")
    text_id = text_saved["id"]
    require(runtime.request("/api/quote")[0] == 405
            and runtime.request("/api/quote", b"x", "text/plain")[0] == 415
            and runtime.request("/api/quote", b" " * 8388609, "application/json")[0] == 413,
            "Quote method/type/encoded limits failed.")
    request = Request(runtime.origin + "/api/quote", json.dumps(text).encode(),
                      {"Content-Type": "application/json", "Origin": "https://other.example.test"})
    try:
        runtime.http.open(request, timeout=15)
        raise RuntimeError("Cross-origin quote was accepted.")
    except __import__("urllib.error", fromlist=["HTTPError"]).HTTPError as exc:
        require(exc.code == 403, "Cross-origin quote did not return 403.")
    runtime.login((runtime.directory / "admin-password").read_text(encoding="ascii").strip())
    sessions = []
    try:
        reader = create_role(runtime, "Quote reader", [LEADS], [])
        editor = create_role(runtime, "Quote manager", [LEADS], [LEADS])
        outsider = create_role(runtime, "Quote outsider", [CATALOG], [])
        sessions += [reader, editor, outsider]
        def action(session, verb="", **fields):
            return session.action(LEADS, type="quote", id=quote_id, action=verb, **fields)
        def text_action(session, verb):
            return session.action(LEADS, type="quote", id=text_id, action=verb)
        require(editor.request(text_action(editor, "downloadText"), b"", FORM)[0] == 404,
                "Pending text could be exported for removal.")
        anonymous = LocalOpenCart(runtime.directory, runtime.port)
        code, body = anonymous.request("/admin/index.php?" + urlencode({"route": LEADS, "type": "quote", "id": quote_id, "action": "download"}))
        require(code in (200, 401, 403) and "Synthetic private quote" not in body and filename not in body,
                "Anonymous visitor received private quote bytes.")
        code, body = outsider.request(action(outsider, "download"))
        require(code in (401, 403) and "Synthetic private quote" not in body, "Unprivileged role received private quote bytes.")
        code, page = reader.request(action(reader))
        require(code == 200 and "&lt;Quote&gt; Example" in page and "<Quote> Example" not in page
                and filename in page and "В очереди" in page, "Native quote detail failed or leaked unescaped contact input.")
        require(reader.request(action(reader, "download"))[0] == 409
                and reader.request(action(reader, "download"), b"", FORM)[0] == 409,
                "Unverified PDF was released without explicit quarantine confirmation.")
        quarantine = Request(runtime.origin + html.unescape(action(reader, "download")),
                             b"confirm_quarantine=1", {"Content-Type": FORM})
        with reader.http.open(quarantine, timeout=15) as response:
            require(response.read() == original and response.headers.get_content_type() == "application/octet-stream"
                    and response.headers.get("Content-Disposition", "").endswith(".quarantine")
                    and "no-store" in response.headers.get("Cache-Control", "")
                    and response.headers.get("X-Content-Type-Options") == "nosniff"
                    and response.headers.get("Content-Disposition", "").startswith("attachment;"),
                    "Native download changed bytes or omitted private attachment headers.")
        require(reader.request(action(reader, "deleteAttachment"), b"", FORM)[0] == 403,
                "Read-only quote role could delete an original.")
        require(reader.request(action(reader, "retry"), b"", FORM)[0] == 403,
                "Read-only quote role could retry a job.")
        for token in (None, uuid4().hex):
            fields = {"route": LEADS, "type": "quote", "id": quote_id, "action": "download"}
            if token is not None:
                fields["user_token"] = token
            code, denied = reader.request("/admin/index.php?" + urlencode(fields))
            require("Synthetic private quote" not in denied and filename not in denied,
                    "Missing or invalid native token exposed an original.")
        require(editor.request(action(editor, "deleteAttachment"), b"", FORM)[0] == 409,
                "Pending original could be deleted.")
        require(editor.request(action(editor, "retry"), b"", FORM)[0] == 409,
                "Pending job could be retried manually.")
        set_failed = ("require '/var/www/html/config.php';require DIR_EXTENSION.'cmteh/system/Database.php';"
                      "$p=\\Cmteh\\Database::connectFromOpenCart();"
                      "$s=$p->prepare('UPDATE '.DB_PREFIX.'cmteh_quote_outbox o JOIN '.DB_PREFIX."
                      "'cmteh_quote q ON q.quote_id=o.quote_id SET o.status=\\'failed\\',o.attempts=3 WHERE q.public_id=?');"
                      "$s->execute(['" + quote_id + "']);")
        runtime.docker("exec", "-T", "web", "php", "-r", set_failed, capture=True)
        code, retried = editor.request(action(editor, "retry"), b"", FORM)
        require(code == 200 and "Ожидает повторной отправки" in retried,
                "Authorized failed-job retry did not preserve the original and restore the queue.")
        with ZipFile(package) as archive:
            cli = archive.read("cli/send-quotes.php")
        require(cli == (ROOT / "bin/send-quotes.php").read_bytes(), "Candidate quote CLI differs from verified source.")
        (runtime.directory / "verified-send-quotes.php").write_bytes(cli)
        # The packaged CLI captures one file per letter: <stem>-<public id>.eml (acknowledgement: <stem>-<id>-ack.eml).
        stem = "http-quote-" + uuid4().hex[:12]
        counts = json.loads(runtime.docker("exec", "-T", "web", "php", "/runtime/verified-send-quotes.php",
                                          "--config=" + CONFIG, "--capture=" + stem + ".eml", "--limit=10", capture=True).stdout)
        require(counts.get("sent", 0) >= 2, "Packaged CLI did not process the saved text and file quote.")
        # Sender comes from private lead-smtp.json when present, otherwise from the built-in capture addresses.
        capture_script = ("require '/var/www/html/config.php';require DIR_EXTENSION.'cmteh/system/Database.php';"
                          "require DIR_EXTENSION.'cmteh/system/SmtpMailer.php';$d=\\Cmteh\\Database::privateDir();"
                          "$a=\\Cmteh\\SmtpMailer::addresses(\\Cmteh\\SmtpMailer::readConfig($d)??\\Cmteh\\SmtpMailer::CAPTURE_ADDRESSES);"
                          "echo $a['from_name'],\"\\n\",$a['from'],\"\\n\";"
                          "echo file_get_contents($d.'/quote-test-capture/" + stem + "-" + quote_id + ".eml');")
        sender_name, sender, captured_raw = runtime.docker("exec", "-T", "web", "php", "-r", capture_script,
                                                           capture=True).stdout.split("\n", 2)
        captured_message = BytesParser(policy=policy.default).parsebytes(captured_raw.encode())
        require([(address.display_name, address.addr_spec) for address in captured_message["From"].addresses]
                == [(sender_name, sender)],
                "Packaged CLI capture did not use the configured decoded sender name and address.")
        # Capture each saved quote independently through its immutable service DTO, no external transport.
        script = ("require '/var/www/html/config.php';require DIR_EXTENSION.'cmteh/system/Quote.php';"
                  "require DIR_EXTENSION.'cmteh/system/QuoteMail.php';"
                  "$q=new \\Cmteh\\Quote(\\Cmteh\\Database::connectFromOpenCart(),DB_PREFIX);"
                  "$v=$q->find('" + quote_id + "');$v['attachment']=$q->attachment('" + quote_id + "');"
                  "echo \\Cmteh\\QuoteMail::message($v,['from'=>'robot@example.test','to'=>'sales@example.test','from_name'=>'СМТЕХНО']);")
        raw = runtime.docker("exec", "-T", "web", "php", "-r", script, capture=True).stdout.encode()
        message = BytesParser(policy=policy.default).parsebytes(raw)
        files = list(message.iter_attachments())
        require(len(files) == 1 and files[0].get_filename() == filename and files[0].get_payload(decode=True) == original
                and message["From"].addresses[0].addr_spec == "robot@example.test"
                and message["To"].addresses[0].addr_spec == "sales@example.test"
                and message["Reply-To"].addresses[0].addr_spec == "quote@example.test"
                and "Первая строка\nВторая строка" in message.get_body(preferencelist=("plain",)).get_content(),
                "Independent MIME parser did not recover original UTF-8 name, bytes, contacts and multiline comment.")
        require(reader.request(action(reader, "deleteAttachment"), b"", FORM)[0] == 403,
                "Read-only role could delete an accepted file.")
        require(reader.request(text_action(reader, "downloadText"), b"", FORM)[0] == 403,
                "Read-only role could prepare a text export for removal.")
        old_opener = reader.http
        old_download = runtime.origin + html.unescape(action(reader, "download"))
        reader.logout()
        with old_opener.open(old_download, timeout=15) as response:
            revoked_body = response.read()
            require(original not in revoked_body and b'form-login' in revoked_body,
                    "Logged-out cookie and token still authorized a quote download.")
        require(editor.request(action(editor, "deleteAttachment"))[0] == 405,
                "GET could mutate an accepted attachment.")
        code, page = editor.request(action(editor, "deleteAttachment"), b"", FORM)
        require(code == 200 and "Вложение удалено сотрудником" in page,
                "Authorized explicit deletion did not preserve quote history.")
        require(editor.request(action(editor, "download"))[0] == 404,
                "Deleted original remained downloadable.")

        confirmation = b"confirm_archive=1"
        archiver = create_role(runtime, "Quote archive operator", [LEADS], [LEADS])
        sessions.append(archiver)
        extract = text_action(editor, "downloadText")
        erase = text_action(editor, "deleteText")
        require(editor.request(extract)[0] == 405 and editor.request(erase)[0] == 405
                and outsider.request(text_action(outsider, "downloadText"), b"", FORM)[0] in (401, 403)
                and editor.request(erase, confirmation, FORM)[0] == 409,
                "Text archive accepted GET, an unrelated role, or removal before export.")
        with editor.http.open(Request(runtime.origin + html.unescape(extract), b"", {"Content-Type": FORM}),
                              timeout=15) as response:
            original_text_bytes = text_original.encode()
            require(response.read() == original_text_bytes and response.headers.get_content_type() == "text/plain"
                    and response.headers.get_content_charset() == "utf-8"
                    and response.headers.get("Content-Length") == str(len(original_text_bytes))
                    and "no-store" in response.headers.get("Cache-Control", "")
                    and response.headers.get("X-Content-Type-Options") == "nosniff"
                    and f"quote-{text_id}.txt" in response.headers.get("Content-Disposition", ""),
                    "Text export changed original bytes or omitted private attachment headers.")
        require(archiver.request(text_action(archiver, "deleteText"), confirmation, FORM)[0] == 409
                and editor.request(erase, b"", FORM)[0] == 400,
                "Text removal accepted another modifying session or missing confirmation.")
        code, archived = editor.request(erase, confirmation, FORM)
        require(code == 200 and "Quote text" in archived and "Текст списка удалён из хранилища" in archived
                and "Передано почтовому серверу" in archived and "Уплотнение" not in archived
                and editor.request(extract, b"", FORM)[0] == 404
                and editor.request(erase, confirmation, FORM)[0] == 409,
                "Text removal lost history, leaked removed content or allowed a second removal.")
        code, body = runtime.request("/api/quote", text_payload, "application/json")
        require(code == 200 and json.loads(body) == {"id": text_id, "replayed": True, "number": text_saved["number"]},
                "Quote acknowledgment changed after removal of the saved text.")
        print("PASS: native text quote export and removal preserve bytes, session scope, history and replay", flush=True)
        print("PASS: public quote HTTP, native access/modify privacy, parsed original MIME and packaged CLI capture", flush=True)
    finally:
        for session in sessions:
            session.logout()
        runtime.logout()


def admin_roles(runtime, lead_id):
    admin_navigation(runtime)
    runtime.login((runtime.directory / "admin-password").read_text(encoding="ascii").strip())
    sessions = []
    try:
        operator = create_role(runtime, "Catalog operator", [MODULE, CATALOG], [CATALOG])
        sessions.append(operator)
        manager = create_role(runtime, "Lead manager", [MODULE, LEADS], [])
        sessions.append(manager)
        readonly = create_role(runtime, "Catalog reader", [CATALOG], [])
        sessions.append(readonly)

        code, body = LocalOpenCart(runtime.directory, runtime.port).request(
            "/admin/index.php?route=" + LEADS + "&id=" + lead_id,
        )
        private_fields = ("0000550380", "Synthetic release acceptance")
        require(code == 200 and 'id="form-login"' in body and not any(field in body for field in private_fields),
                "An anonymous browser received a protected lead.")
        code, body = operator.request(operator.action(LEADS, id=lead_id))
        require(code in (401, 403) and not any(field in body for field in private_fields),
                "A catalog operator could open a lead.")
        require(manager.request(manager.action(CATALOG))[0] in (401, 403),
                "A lead manager could open the catalog editor.")
        require(operator.request(operator.action(MODULE + ".upgrade"), b"", FORM)[0] == 403,
                "An operator could execute the administrator's migration action.")
        code, page = manager.request(manager.action(LEADS))
        require(code == 200 and lead_id in page and "В очереди" in page,
                "The manager could not list an accepted lead.")
        lead_visible(manager, lead_id)
        print("PASS: native OpenCart sessions separate catalog, lead and migration permissions", flush=True)

        slug = "release-check-" + uuid4().hex[:8]
        title = "Проверочная публикация " + slug
        fields = {"id": slug, "slug": slug, "title": title, "h1": title, "content": "<p>Синтетика</p>",
                  "status": "draft", "is_indexable": "0"}

        def save(session, status, **query):
            revision = editor_revision(session, session.action(CATALOG, type="page", **(query or {"new": "1"})))
            payload = urlencode(fields | {"status": status, "record_revision": revision}).encode("ascii")
            return session.request(session.action(CATALOG, type="page", **query), payload, FORM)

        code, body = operator.request(operator.action(CATALOG, type="page", new="1"))
        require(code == 200 and 'name="title"' in body, "The operator could not open the catalog editor.")
        require(save(readonly, "published")[0] == 403 and runtime.request("/" + slug)[0] == 404,
                "Access without modify permission allowed a catalog mutation.")
        for state, expected in (("draft", 404), ("published", 200), ("archived", 404)):
            code, body = save(operator, state, **({"id": slug} if state != "draft" else {}))
            require(code == 200 and "Запись сохранена" in body, f"Operator could not save {state} via the admin form.")
            code, body = runtime.request("/" + slug)
            require(code == expected and (expected != 200 or title in body),
                    f"The public page does not reflect the {state} admin action.")
        print("PASS: native editor creates draft, publishes and archives; access alone cannot save", flush=True)
    finally:
        for session in sessions:
            session.logout()
        runtime.logout()


def admin_navigation(runtime):
    """Exercise installed event hooks, real native screens and role-specific links."""
    anonymous = LocalOpenCart(runtime.directory, runtime.port)
    code, login = anonymous.request(anonymous.action("common/login"))
    require(code == 200 and "Вход в панель управления" in login and "Имя пользователя" in login,
            "Native login is not translated by the installed extension.")
    runtime.login((runtime.directory / "admin-password").read_text(encoding="ascii").strip())
    sessions = []
    try:
        def snapshot():
            query = ("SELECT `key`, value FROM oc_setting WHERE `key` IN "
                     "('config_language','config_language_id','config_language_admin') ORDER BY `key`; "
                     "SELECT user_group_id, permission FROM oc_user_group ORDER BY user_group_id;")
            return runtime.docker("exec", "-T", "db", "sh", "-ec",
                                  'export MYSQL_PWD="$(cat /runtime/db-root-password)"; '
                                  'mysql -uroot -NB cmteh_dev -e "$1"', "language-snapshot", query,
                                  capture=True).stdout

        before = snapshot()
        for _ in range(2):
            require(admin_post(runtime, MODULE + ".upgrade", {}).get("success"), "Admin upgrade failed.")
        require(snapshot() == before, "Admin translation changed the existing data/store language.")
        event_count = runtime.docker("exec", "-T", "db", "sh", "-ec",
                                    'export MYSQL_PWD="$(cat /runtime/db-root-password)"; '
                                    'mysql -uroot -NB cmteh_dev -e "SELECT COUNT(*) FROM oc_event '
                                    "WHERE code IN ('cmteh_admin_menu','cmteh_admin_language','cmteh_admin_header','cmteh_admin_dashboard') AND status=1\"",
                                    capture=True).stdout.strip()
        require(event_count == "4", "Repeat upgrade duplicated or failed to activate admin events.")
        for route, words in (
            ("catalog/product", ["Товары", "Название товара", "Фильтр"]),
            ("catalog/product.form", ["Добавить товар", "Описание", "Мета-заголовок"]),
            ("catalog/category.form", ["Добавить категорию", "Родительская категория"]),
            ("catalog/manufacturer.form", ["Добавить бренд", "Название бренда"]),
            ("common/filemanager", ["Изображения"]),
            ("common/filemanager.list", ["Название папки", "Загрузить"]),
        ):
            code, page = runtime.request(runtime.action(route))
            require(code == 200 and all(word in page for word in words), f"Native {route} screen is not Russian.")
        code, rejected = runtime.request(runtime.action("catalog/manufacturer.save"), b"name=", FORM)
        require(code == 200 and "Название бренда" in str(json.loads(rejected).get("error", {})),
                "Native form validation did not return its Russian field error.")
        editor = create_role(runtime, "Navigation editor", [MODULE, CATALOG, LEADS], [CATALOG])
        sessions.append(editor)
        code, page = editor.request(editor.action(MODULE))
        for label in ("Товары", "Категории", "Бренды", "Страницы", "Главная страница", "Статьи",
                      "Меню и подвал", "Заявки", "Настройки сайта"):
            require(label in page, f"Direct admin navigation misses {label}.")
        manager = create_role(runtime, "Navigation lead manager", [LEADS], [])
        operator = create_role(runtime, "Navigation catalog operator", [CATALOG, "catalog/category"], [CATALOG])
        sessions += [manager, operator]
        for session, route, expected, forbidden in (
            (manager, LEADS, LEADS, CATALOG), (operator, CATALOG, CATALOG, LEADS),
        ):
            code, page = session.request(session.action(route))
            menu = re.search(r'<nav id="column-left".*?</nav>', page, re.S)
            require(code == 200 and menu and expected in menu[0] and forbidden not in menu[0],
                    "Direct menu does not follow the role's existing access permissions.")
        require(operator.request(operator.action(LEADS))[0] in (401, 403), "Catalog role can access leads.")
        require(manager.request(manager.action(CATALOG))[0] in (401, 403), "Lead role can access catalog.")
        print("PASS: Russian native screens, direct ACL menu and repeat upgrade preserve the data language", flush=True)
    finally:
        for session in sessions:
            session.logout()
        runtime.logout()


def editorial_content(runtime):
    runtime.login((runtime.directory / "admin-password").read_text(encoding="ascii").strip())

    editor = None

    def save(kind, record_id, **fields):
        fields |= {"id": record_id, "status": fields.get("status", "published"), "is_indexable": "1"}
        action = editor.action(CATALOG, type=kind, id=record_id)
        fields["record_revision"] = editor_revision(editor, action)
        code, body = editor.request(
            action,
            urlencode(fields, doseq=True).encode("ascii"), FORM,
        )
        require(code == 200 and "Запись сохранена" in body, f"Admin could not save {kind} {record_id} (HTTP {code}).")

    def page(path, expected):
        status, body = runtime.request(path)
        require(status == 200 and all(value in body for value in expected),
                f"Public {path} did not reflect the editor's saved values.")
        return body

    try:
        editor = create_role(runtime, "Content editor", [MODULE, CATALOG], [CATALOG])
        page("/delivery", ["Порядок поставки"])
        save("page", "storefront-delivery", slug="delivery", title="Доставка для проверки",
             h1="Новые условия доставки", intro="Вступление редактора",
             content="<p><strong>Публикуемый текст доставки</strong></p><script>unsafe-marker</script>",
             sections_json=json.dumps([{"key": "", "section_type": "custom",
                 "title": "Добавленный раздел", "text": "<p>Текст нового раздела</p>", "items": []}]))
        delivery = page("/delivery", ["Новые условия доставки", "Вступление редактора",
                                      "<strong>Публикуемый текст доставки</strong>", "Добавленный раздел",
                                      "Текст нового раздела"])
        require("unsafe-marker" not in delivery, "The public page retained unsafe editor markup.")

        save("site", "mock-site", company_name="Компания для проверки", phone="+7 (900) 000-00-15",
             email="editor@example.test", logo="catalog/opencart-logo.png",
             footer_text="Изменённое описание в подвале",
             footer_sections_title="Проверка редактора подвала")
        page("/contacts", ['href="tel:+79000000015"', 'mailto:editor@example.test',
                          'src="/image/catalog/opencart-logo.png"', "Изменённое описание в подвале",
                          "Проверка редактора подвала"])

        menu = {"slug": "header-articles", "label": "Публикации из редактора", "internal_target": "/articles",
                "location": "header", "sort_order": "99"}
        save("navigation", "header-articles", **menu)
        page("/", ["Публикации из редактора"])
        save("navigation", "header-articles", status="archived", **menu)
        body = page("/", ["Компания для проверки"])
        require("Публикации из редактора" not in body, "Archived navigation still appeared.")

        result = admin_post(runtime, MODULE + ".upgrade", {})
        require(result.get("success"), "The repeat editorial migration failed.")
        page("/delivery", ["Новые условия доставки", "Добавленный раздел"])
        body = page("/", ["Компания для проверки", "Проверка редактора подвала"])
        require("Публикации из редактора" not in body, "The migration republished archived navigation.")
        print("PASS: editing delivery, sections, contacts, logo and footer reaches the storefront; migration preserves edits", flush=True)
    finally:
        if editor:
            editor.logout()
        runtime.logout()


def native_catalog_editor(runtime):
    run_php_suite(runtime, "admin-catalog-integration.php")
    runtime.login((runtime.directory / "admin-password").read_text(encoding="ascii").strip())

    def save_category(slug, label, *, category_id=0, parent_id=0, status=1):
        fields = {
            "category_id": category_id, "parent_id": parent_id, "status": status,
            "category_store[]": [0], "category_seo_url[0][1]": slug,
            "category_description[1][name]": label, "category_description[1][meta_title]": label,
            "category_description[1][description]": "<p>Текст штатного редактора</p>",
            "category_description[1][meta_description]": "",
            "category_description[1][meta_keyword]": "",
        }
        result = admin_post(runtime, "catalog/category.save", fields)
        require(result.get("success"), "Native OpenCart category editor rejected a valid record.")
        return category_id or int(result["category_id"])

    def save_product(slug, title, article, category_id, *, product_id=0, manufacturer_id=0, price=123.45,
                     expect_removed_category=False):
        fields = {
            "product_id": product_id, "model": article, "status": "1", "price": price,
            "manufacturer_id": manufacturer_id,
            "date_available": "2020-01-01", "product_store[]": [0], "product_category[]": [category_id],
            "product_seo_url[0][1]": slug, "product_description[1][name]": title,
            "product_description[1][description]": "<p>Описание штатного товара</p>",
            "product_description[1][meta_title]": title, "product_description[1][tag]": "",
            "product_description[1][meta_description]": "", "product_description[1][meta_keyword]": "",
        }
        if expect_removed_category:
            status, body = runtime.request(runtime.action("catalog/product.save"),
                                           urlencode(fields, doseq=True).encode("ascii"), FORM)
            require(status == 200, "Native product form did not return its validation response.")
            result = json.loads(body)
            error = result.get("error", {})
            require(isinstance(error, dict) and error.get("warning") == "Категория была удалена. Обновите форму товара."
                    and not result.get("success"), "Native product editor did not explain that the category had been removed.")
            return None
        result = admin_post(runtime, "catalog/product.save", fields)
        require(result.get("success"), "Native OpenCart product editor rejected a valid record.")
        return product_id or int(result["product_id"])

    def catalog_snapshot():
        # Compare real native IDs, hierarchy, products, links and public projections without logging data.
        script = r'''require '/var/www/html/config.php';
require '/workspace/extension/cmteh/system/Database.php';
$pdo=\Cmteh\Database::connectFromOpenCart(); $state=[];
foreach (['category','category_description','category_path','category_to_store','product',
          'product_description','product_to_category','cmteh_category','cmteh_product','cmteh_route'] as $table) {
    $state[$table]=$pdo->query('SELECT * FROM `'.DB_PREFIX.$table.'` ORDER BY 1,2')->fetchAll(PDO::FETCH_ASSOC);
}
echo hash('sha256',json_encode($state,JSON_THROW_ON_ERROR));'''
        return runtime.docker("exec", "-T", "web", "php", "-r", script, capture=True).stdout.strip()

    def race_category_delete(category_id, product_id):
        # A writer takes the category relationship mutex before the delete request begins.
        # Commit the assignment only when MySQL observes the blocked native delete request.
        script = r'''require '/var/www/html/config.php';
require '/workspace/extension/cmteh/system/Database.php';
$category=(int)$argv[1]; $product=(int)$argv[2];
$pdo=\Cmteh\Database::connectFromOpenCart();
$pdo->beginTransaction();
$pdo->query('SELECT category_id FROM `'.DB_PREFIX.'category` WHERE category_id='.$category.' LOCK IN SHARE MODE')->fetchColumn();
echo "READY\n"; flush();
$until=microtime(true)+7;
while (microtime(true)<$until) {
    foreach ($pdo->query('SELECT INFO FROM information_schema.PROCESSLIST WHERE ID<>CONNECTION_ID() AND DB=DATABASE() AND INFO IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN) as $sql) {
        if (str_contains($sql, '`'.DB_PREFIX.'category`') && preg_match('/\b(?:FOR UPDATE|DELETE FROM)\b/', $sql) && preg_match('/\b'.$category.'\b/', $sql)) {
            $pdo->exec('INSERT INTO `'.DB_PREFIX.'product_to_category` (product_id,category_id) VALUES ('.$product.','.$category.')');
            $pdo->commit();
            exit;
        }
    }
    usleep(20000);
}
$pdo->rollBack();
throw new RuntimeException('The native category deletion did not reach its database lock');'''
        command = ["docker", "exec", runtime.project + "-web-1", "php", "-r", script, "--", str(category_id), str(product_id)]
        with subprocess.Popen(command, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True, encoding="utf-8") as writer:
            require(writer.stdout.readline().strip() == "READY", "The concurrent category fixture did not acquire its row lock.")
            status, body = runtime.request(runtime.action("catalog/category.delete"),
                                           urlencode({"selected[]": category_id}).encode("ascii"), FORM)
            _, errors = writer.communicate(timeout=9)
            require(writer.returncode == 0, "The concurrent category fixture failed. " + errors.strip())
        result = json.loads(body)
        require(status == 200 and isinstance(result.get("error"), str) and not result.get("success"),
                "Native deletion removed a category whose concurrent product assignment committed.")

    try:
        nonce = uuid4().hex[:8]
        parent_slug, child_slug, product_slug = ("test-" + prefix + "-" + nonce for prefix in ("parent", "child", "product"))
        parent = save_category(parent_slug, "Штатный каталог " + nonce)
        child = save_category(child_slug, "Штатный подраздел " + nonce, parent_id=parent)
        product = save_product(product_slug, "Штатный товар " + nonce, "OLD-" + nonce, child)
        empty_slug = "test-unlinked-" + nonce
        empty = save_category(empty_slug, "Несвязанная тестовая категория " + nonce)
        before_delete = catalog_snapshot()
        for protected in (parent, child):
            status, body = runtime.request(runtime.action("catalog/category.delete"),
                                           urlencode({"selected[]": [empty, protected]}, doseq=True).encode("ascii"), FORM)
            require(status == 200, "Native category dependency refusal did not return its JSON response.")
            denied = json.loads(body)
            require(isinstance(denied.get("error"), str) and "Категор" in denied["error"] and not denied.get("success"),
                    "Native deletion did not clearly reject the complete dependent category batch.")
            require(catalog_snapshot() == before_delete,
                    "Denied native deletion changed category IDs, paths, products, links or public projections.")
            require(runtime.request("/category/" + empty_slug)[0] == 200
                    and runtime.request("/category/" + child_slug)[0] == 200
                    and runtime.request("/product/" + product_slug)[0] == 200,
                    "Denied category deletion changed an existing public URL.")
        require(admin_post(runtime, "catalog/category.delete", {"selected[]": [empty]}).get("success"),
                "Native deletion rejected an unlinked synthetic category.")
        require(runtime.request("/category/" + empty_slug)[0] == 410,
                "Native deletion of an unlinked category did not retire its URL.")
        before_stale_product = catalog_snapshot()
        save_product("test-stale-" + nonce, "Товар из устаревшей формы " + nonce, "STALE-" + nonce, empty,
                     expect_removed_category=True)
        save_product(product_slug, "Правка из устаревшей формы " + nonce, "STALE-" + nonce, empty,
                     product_id=product, expect_removed_category=True)
        route_status, _ = runtime.request(runtime.action("extension/cmteh/event/cmteh_catalog.productSave"), b"", FORM)
        require(route_status in (401, 403), "The save wrapper accepted a direct request without native dispatch.")
        require(catalog_snapshot() == before_stale_product,
                "A rejected product save changed native records, links or public projections.")
        print("PASS: native product form warns about a removed category and rolls back create and edit", flush=True)
        print("PASS: native category deletion denies whole dependent batches without mutations; unlinked deletion returns URL410", flush=True)
        racing_slug = "test-racing-" + nonce
        racing = save_category(racing_slug, "Тестовая категория для гонки " + nonce)
        race_category_delete(racing, product)
        require(runtime.request("/category/" + racing_slug)[0] == 200, "The dependent category URL was unexpectedly removed.")
        print("PASS: native category deletion waits for an in-flight assignment and preserves the category", flush=True)
        code, body = runtime.request("/category/" + parent_slug)
        require(code == 200 and "Штатный подраздел " + nonce in body and "Штатный товар " + nonce in body,
                "Native category tree did not appear or roll up its descendant's product.")
        brand_slug = "test-brand-" + nonce
        brand_label = "Штатный бренд " + nonce
        created = admin_post(runtime, "catalog/manufacturer.save", {
            "name": brand_label, "manufacturer_store[]": [0], "manufacturer_seo_url[0][1]": brand_slug,
        })
        require(created.get("success"), "Native OpenCart manufacturer editor rejected a valid record.")
        save_product(product_slug, "Обновлённый товар " + nonce, "NEW-" + nonce, child, product_id=product,
                     manufacturer_id=int(created["manufacturer_id"]), price=234.56)
        code, body = runtime.request("/brand/" + brand_slug)
        require(code == 200 and brand_label in body and "Обновлённый товар " + nonce in body,
                "The native brand did not appear with its product.")
        found = runtime.request_json("/api/search?q=" + "NEW-" + nonce)
        require(any(row["slug"] == product_slug and row["sku"] == "NEW-" + nonce
                    and float(row["price"]) == 234.56 for row in found["data"]),
                "Native product changes did not update the existing search projection.")
        code, body = runtime.request("/product/" + product_slug)
        require(code == 200 and "Обновлённый товар " + nonce in body, "The edited product lost its public URL.")
        save_category(child_slug, "Скрытый штатный подраздел", category_id=child, parent_id=parent, status=0)
        require(runtime.request("/category/" + child_slug)[0] == 404, "A disabled native category stayed visible.")
        require(admin_post(runtime, "catalog/product.delete", {"selected[]": [product]}).get("success"),
                "Native OpenCart did not delete the test product.")
        deleted_status, deleted_page = runtime.request("/product/" + product_slug)
        require(deleted_status == 410 and "Обновлённый товар " + nonce not in deleted_page,
                "A deleted native product did not retire its URL or retained its content.")
        print("PASS: native OpenCart creates categories, subcategories and products and updates the storefront/search", flush=True)
    finally:
        runtime.logout()


def verify_media(runtime):
    fixture = runtime.directory / "media-fixture.ndjson"
    media = (
        ("00000000-0000-4000-8000-000000000161", "gate-public.png", "published"),
        ("00000000-0000-4000-8000-000000000162", "gate-private.png", "draft"),
    )
    tiny_png = "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aKZ0AAAAASUVORK5CYII="
    runtime.docker("exec", "-T", "web", "sh", "-ec",
                   'install -d -m 0755 /var/www/cmteh-private/media; for target in gate-public gate-private; do '
                   'printf %s "$1" | base64 -d > "/var/www/cmteh-private/media/$target.png"; done', "media", tiny_png)
    fixture.write_text("".join(json.dumps({
        "type": "media", "data": {"uuid": uuid, "path": name, "filename": name, "mime": "image/png",
                                    "status": status, "owners": [{"type": "product", "id": "mock-11"}]},
    }) + "\n" for uuid, name, status in media), encoding="utf-8")
    reports = import_fixture(runtime, "/runtime/media-fixture.ndjson", 2, "release-media")
    public = "/api/assets/" + media[0][0]
    with runtime.http.open(runtime.origin + public, timeout=15) as response:
        require(response.status == 200 and response.headers.get_content_type() == "image/png"
                and response.read().startswith(b"\x89PNG\r\n\x1a\n"), "The approved raster file did not stream.")
    denied = ("/api/assets/" + media[1][0], "/api/assets/00000000-0000-4000-8000-000000000163",
              "/cmteh-private/media/gate-private.png", "/media/gate-private.png")
    for path in denied:
        require(runtime.request(path)[0] == 404, "A private or unknown media route did not return 404.")
    print("PASS: approved media streams; draft, unknown and direct-file paths return 404", flush=True)
    return reports


def receipt_checkpoint(runtime, mode, label):
    source = ROOT.parent / "operations" / "checkpoint.php"
    target = "/tmp/cmteh-checkpoint.php"
    runtime.docker("cp", str(source), "web:" + target)
    report = runtime.docker("exec", "-T", "web", "php", target, CONFIG, mode, label, capture=True)
    return json.loads(report.stdout)


def check_recovery(runtime, upstream, lead_id):
    inventory_token = uuid4().hex[:12]
    runtime.login((runtime.directory / "admin-password").read_text(encoding="ascii").strip())
    try:
        manager = create_role(runtime, "Recovery manager", [LEADS], [])
    finally:
        runtime.logout()
    archive = "export MYSQL_PWD=\"$(cat /runtime/db-root-password)\"; umask 077; "
    dump = "mysqldump -uroot --single-transaction --hex-blob --no-tablespaces --set-gtid-purged=OFF cmteh_dev"
    try:
        lead_visible(manager, lead_id)
        seeded = inventory_recovery_fixture(runtime, "seed", inventory_token)
        require(seeded.get("seeded") is True, "Recovery fixture did not create its pre-backup opening balance.")
        runtime.docker("exec", "-T", "db", "sh", "-ec",
                       archive + dump + " >/tmp/cmteh-recovery-earlier.sql")
        advanced = inventory_recovery_fixture(runtime, "advance", inventory_token)
        require(advanced.get("advanced") is True, "Recovery fixture did not create post-backup warehouse activity.")
        inventory_lead = advanced.get("lead_public_id", "")
        require(re.fullmatch(r"[A-Za-z0-9-]{20,40}", inventory_lead) is not None,
                "Recovery fixture did not return a bounded synthetic lead ID.")
        baseline = receipt_checkpoint(runtime, "capture", "baseline")
        require(receipt_checkpoint(runtime, "exact", "baseline") == baseline, "Receipt checkpoint is unstable.")
        late = submit_lead(runtime, "после снимка")
        runtime.start(upstream, refresh=True)
        after = receipt_checkpoint(runtime, "compare", "baseline")
        require(after["added"] == 1 and after["high"] > baseline["high"],
                "Late request was lost or numbering regressed after compatible rollback.")
        verified = inventory_recovery_fixture(runtime, "verify", inventory_token)
        require(verified.get("verified") is True, "Compatible update did not preserve post-backup inventory and RFQ snapshots.")
        lead_visible(manager, lead_id)
        lead_visible(manager, late)
    finally:
        manager.logout()

    runtime.docker("exec", "-T", "db", "sh", "-ec", archive + dump + " >/tmp/cmteh-recovery-latest.sql\n" + """
        old=cmteh_verify_earlier_$3
        new=cmteh_verify_latest_$3
        mysql -uroot -e "CREATE DATABASE $old CHARACTER SET utf8mb4; CREATE DATABASE $new CHARACTER SET utf8mb4"
        trap 'mysql -uroot -e "DROP DATABASE $old; DROP DATABASE $new"; rm -f /tmp/cmteh-recovery-earlier.sql /tmp/cmteh-recovery-latest.sql' EXIT
        mysql -uroot "$old" </tmp/cmteh-recovery-earlier.sql
        mysql -uroot "$new" </tmp/cmteh-recovery-latest.sql
        query="SELECT COUNT(*) FROM oc_cmteh_lead l JOIN oc_cmteh_lead_item i USING (lead_id) JOIN oc_cmteh_lead_outbox o USING (lead_id) WHERE i.article='0000550380' AND i.quantity=3 AND l.public_id="
        test "$(mysql -uroot -NB "$old" -e "$query '$1'")" = 1
        test "$(mysql -uroot -NB "$old" -e "$query '$2'")" = 0
        test "$(mysql -uroot -NB "$new" -e "$query '$1'")" = 1
        test "$(mysql -uroot -NB "$new" -e "$query '$2'")" = 1
        test "$(mysql -uroot -NB cmteh_dev -e "$query '$2'")" = 1
        inventory="warehouse-recovery-$4-"
        test "$(mysql -uroot -NB "$old" -e "SELECT COUNT(*) FROM oc_cmteh_inventory_command WHERE request_key IN ('${inventory}transfer','${inventory}reserve')")" = 0
        test "$(mysql -uroot -NB "$old" -e "SELECT COUNT(*) FROM oc_cmteh_lead WHERE public_id='$5'")" = 0
        test "$(mysql -uroot -NB "$new" -e "SELECT COUNT(*) FROM oc_cmteh_inventory_command WHERE request_key IN ('${inventory}transfer','${inventory}reserve')")" = 2
        test "$(mysql -uroot -NB "$new" -e "SELECT COUNT(*) FROM oc_cmteh_lead l JOIN oc_cmteh_lead_item i USING (lead_id) JOIN oc_cmteh_lead_inventory w USING (lead_id,position) WHERE l.public_id='$5' AND w.warehouse_code='REC-B-$4' AND w.unit_price='575.00'")" = 1
    """, "recovery", lead_id, late, uuid4().hex[:12], inventory_token, inventory_lead)
    inventory_recovery_fixture(runtime, "cleanup", inventory_token)
    runtime.docker("exec", "-T", "web", "sh", "-ec", """
        scratch=$(mktemp -d /tmp/cmteh-release-media.XXXXXX)
        trap 'rm -rf "$scratch"' EXIT
        tar -C /var/www/cmteh-private -cf "$scratch/media.tar" media
        mkdir "$scratch/restored"
        tar -C "$scratch/restored" -xf "$scratch/media.tar"
        cmp /var/www/cmteh-private/media/gate-public.png "$scratch/restored/media/gate-public.png"
        cmp /var/www/cmteh-private/media/gate-private.png "$scratch/restored/media/gate-private.png"
    """)
    print("PASS: compatible code update preserves post-backup transfer, reservation and immutable warehouse RFQ snapshot; old backup stays separate",
          flush=True)


def collect_browser(runtime, tooling, reference, evidence):
    browser_dir = ROOT / "tests" / "browser"
    password_file = runtime.directory / "admin-cms-password"
    runtime.login((runtime.directory / "admin-password").read_text(encoding="ascii").strip())
    try:
        # Separate synthetic account: never add permissions to an existing group.
        browser_routes = [MODULE, CATALOG, "catalog/product", "catalog/category", "catalog/manufacturer",
                          "common/filemanager"]
        browser_editor = create_role(runtime, "Browser catalog editor", browser_routes,
                                     [route for route in browser_routes if route != MODULE],
                                     password_file=password_file)
    finally:
        runtime.logout()
    username = browser_editor.username
    browser_editor.logout()
    env = os.environ | {"CMTEH_BROWSER_BASE": runtime.origin, "CMTEH_BROWSER_TOOLING": str(tooling),
                        "CMTEH_BROWSER_EVIDENCE": str(evidence),
                        "CMTEH_ADMIN_CMS_SCENARIO": "full",
                        "CMTEH_ADMIN_USERNAME": username,
                        "CMTEH_ADMIN_PASSWORD_FILE": str(password_file)}
    for name in ("storefront.mjs", "cart-concurrency.mjs", "admin-cms.mjs", "admin-shell.mjs", "capture.mjs"):
        subprocess.run(["node", str(browser_dir / name)], env=env, check=True)

    pairs = []
    for width in WIDTHS:
        for page in PAGES:
            stem = f"{page}-{width}.png"
            original = reference / ("reference-" + stem)
            shutil.copyfile(original, evidence / original.name)
            pairs.append(f'<section><h2>{page} · {width}px</h2><div>'
                         f'<img loading="lazy" width="{width}" src="reference-{stem}" alt="Эталон">'
                         f'<img loading="lazy" width="{width}" src="candidate-{stem}" alt="OpenCart"></div></section>')
    (evidence / "visual-comparison.html").write_text(
        '<!doctype html><html lang="ru"><meta charset="utf-8"><title>СМ ТЕХНО · сравнение</title>'
        '<style>body{margin:2rem;font:1rem system-ui}section{margin:2rem 0}'
        'section div{display:grid;grid-template-columns:1fr 1fr;gap:1rem;align-items:start}'
        'img{max-width:100%;height:auto;border:1px solid #ccc}</style>'
        '<h1>СМ ТЕХНО · 18 пар снимков</h1><p>Слева Next.js 61a10e2. Справа OpenCart.</p>'
        + "".join(pairs) + '</html>\n', encoding="utf-8",
    )


def preflight(tooling, reference):
    require((tooling / "node_modules" / "playwright").is_dir(), "Install locked Playwright tooling before the gate.")
    for width in WIDTHS:
        for page in PAGES:
            path = reference / f"reference-{page}-{width}.png"
            require(path.is_file(), f"Missing reference capture: {path.name}")
            with path.open("rb") as stream:
                require(stream.read(8) == b"\x89PNG\r\n\x1a\n", f"Invalid reference PNG: {path.name}")


def run_http(runtime, evidence):
    command = [sys.executable, str(ROOT / "tests" / "http-storefront.py"), "--base", runtime.origin]
    result = subprocess.run(command, stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
                            env=os.environ | {"PYTHONIOENCODING": "utf-8"},
                            text=True, encoding="utf-8", check=False)
    (evidence / "http-storefront.txt").write_text(result.stdout, encoding="utf-8")
    print(result.stdout, end="", flush=True)
    result.check_returncode()


def sha256(path):
    with path.open("rb") as stream:
        digest = hashlib.sha256()
        for part in iter(lambda: stream.read(1024 * 1024), b""):
            digest.update(part)
    return digest.hexdigest()
