"""Exercise the opt-in private migration and the original, unmodified Food Orders tests."""
from pathlib import Path
import argparse
import runpy
import sqlite3
import subprocess
import tempfile

stage = runpy.run_path(str(Path(__file__).with_name('stage-pickup.py')))
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--projects', type=Path, required=True)
args = parser.parse_args()

with tempfile.TemporaryDirectory(prefix='pickup-trial-') as temp:
    test = Path(temp)
    stage['build'](args.projects, test)
    files = stage['files'](test / 'staged/FoodOrders/pack/food-orders.softn')
    sql = files['backend/migrations/002_pickup.sql'].decode()
    db = sqlite3.connect(':memory:')
    db.executescript(files['backend/schema.sql'].decode())
    db.execute("""INSERT INTO orders(client_name,phone,pickup_date,pickup_time,total_cents,status,version)
                VALUES('Synthetic','0400000000','2027-01-01','18:00',500,'ready',3)""")
    before = db.execute('SELECT * FROM orders').fetchall()
    for _ in range(2):
        db.executescript(sql)
        if db.execute('SELECT * FROM orders').fetchall() != before:
            raise ValueError('Changed an existing order')
        for table in ('pickup_setup', 'pickup_ready'):
            if db.execute(f'SELECT COUNT(*) FROM {table}').fetchone()[0]:
                raise ValueError(f'Invented {table} data')
    db.close()
    for name, content in files.items():
        if not name.startswith('backend/'):
            continue
        destination = (test / 'source' / name).resolve()
        if not destination.is_relative_to(test.resolve() / 'source' / 'backend'):
            raise ValueError('Unexpected archive member')
        destination.parent.mkdir(exist_ok=True, parents=True)
        destination.write_bytes(content)
    acceptance = test / 'tests/acceptance.test.php'
    acceptance.parent.mkdir()
    acceptance.write_bytes((args.projects / 'FoodOrders/tests/acceptance.test.php').read_bytes())
    subprocess.run(['php', str(acceptance)], cwd=test, check=True, timeout=60)
    print('Verified standalone Food Orders, v1 migration replay and no historical ready events.')
