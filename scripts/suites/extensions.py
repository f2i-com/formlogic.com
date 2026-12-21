"""Inspect exact X candidate DDL without loading guest SQL, PHP or customer databases."""
import argparse
from hashlib import sha256
import json
from pathlib import Path
import re
from zipfile import ZipFile

ROOT = Path(__file__).resolve().parents[2]
API = ROOT / "formlogic/backend"
DESIGN = ROOT / "docs/suites/design/extension-designs.txt"
DEST = API / "resources/workspace/suite-extensions.v1.json"

# Reviewed source evidence (minimum columns only), receiving resource,
# guard exercised at manual release and review, outstanding qualification.
EVIDENCE = """defects id project_id status updated_at|defects|sameSite|Project-to-property mapping and observed instant. Creation and due dates do not establish observation.
orders id status version|orders|pickupEligible|Ready transition timestamp, branch binding and explicit pickup choice. Pickup time is not the ready time.
cafe_orders id order_number status|issues|wholeCups|Approved reusable cup count and station. Do not infer cups from sales or item text.
reservations id party_size res_date status|dining_groups|partyFits|Confirmed sitting binding and current remaining capacity. Review cannot reserve seats.
catering_jobs id event_date guest_count status|orders|inTime|Owner-confirmed servings and zoned due time distinct from the event date.
shop_orders id order_type status|orders|ticketActive|Precise ready timestamp and approved branch. Recheck cancellation at decision.
job_cards id vehicle_id status|sets|sameVehicle|Explicit storage-set mapping, vehicle authority and required pickup time.
site_visits id job_id visit_date|versions|currentQuote|Binding to an issued quote revision and explicit approval for release.
cleaning_jobs id scheduled_date status|agreements|roundUnique|Stable site and recurring round identifiers plus explicit interval.
vehicles id status updated_at|runs|fleetFree|Verified vehicle calendar and non-overlapping availability interval.
work_orders id request_id status updated_at|requests|progressOnly|Cross-system strata request reference and approved status translation. No closure.
turnovers id property_id turnover_date start_time|packs|currentCheckout|Authoritative checkout revision, zoned turnaround and exact linen set count.
stock_movements id movement_type move_date|goods|noCharge|Counterflow has movements but no qualified sale revision or branch-scoped sale record.
products id stock_on_hand updated_at|products|sameUnit|Mapped stock unit, material and reconciled unallocated quantity.
farm_jobs id paddock_id scheduled_date status|fields|machineFree|Reviewed machine calendar, field identity and requested instant.
walks id walk_date start_time minutes status version|handovers|custodianConsent|Stable pet reference and explicit current custodian permission. Dog name is not an identity.
walks id pet_id walk_date status|stops|sameZone|Approved service zone and pet alias without addresses.
appointments id appt_date appt_time status|rooms|noPatientFields|Approved slot duration, room and time zone. Intake does not authorise clinical disclosure.
appointments id appt_date appt_time duration_minutes status|blocks|chairFree|Explicit chair assignment and overlap check. A stylist does not identify a chair.
lessons id lesson_date start_time duration|sessions|noEnrolment|Approved course and session binding plus requested seats. No student data.
sessions id session_date session_time status|stock|showShortfall|Owner-selected equipment item, quantity and current returns check.
speakers id session_slot status|productions|currentDates|A speaker slot is not a versioned event calendar. Require event and exact zoned times.
bookings id space_id booking_date start_time end_time status|sessions|recurrenceFree|Reviewed space alias, time zone and recurring-series conflict check.
repair_jobs id device_id status updated_at|devices|noDeviceAction|Verified physical asset alias and completion state. No deployment command.
au_annual_reviews id review_date status|periods|australianEntity|Explicit Australian entity, reporting period and AUD. Adviser reviews are not reporting periods.
us_annual_reviews id review_date status|periods|usEntity|Explicit US entity, reporting period and USD. Adviser reviews are not reporting periods.
onboardings id start_date updated_at|starters|approvedStart|Stable approved-start revision, revocation source and site alias. No employee particulars.
ohs_training id completion_date is_mandatory|requirements|trainingOnly|Approved role, course and requirement deadline. Completion and expiry do not prove competence.
support_tickets id status created_at|requests|noRefund|Product binding and authenticated opening instant with explicit time zone.
ak_appointments id call_id status appt_date appt_time|openings|callerConsent|Qualified Aokie consent event, caller agreement time and unexpired slot. A missed call is insufficient.
invoices id job_id status updated_at|jobs|noPosting|Business currency, posted invoice revision and exact job binding. No cost or payment writes.""".splitlines()


def inspect(folder, table, columns):
    meta = json.loads((folder / "pack.json").read_bytes())
    archive = (folder / meta["softnArchive"]).resolve()
    if archive.parent != folder.resolve() or archive.suffix != ".softn":
        raise ValueError("Unexpected archive")
    body = archive.read_bytes()
    digest = sha256(body).hexdigest()
    if meta.get("softnArchiveSha256") not in (None, digest):
        raise ValueError(f"Archive changed {meta['slug']}")
    with ZipFile(archive) as guest:
        schema, = [name for name in guest.namelist() if name.endswith("/schema.sql")]
        if guest.getinfo(schema).file_size > 4_000_000:
            raise ValueError("Schema too large")
        sql = guest.read(schema).decode("utf-8-sig")
    rows = re.findall(r'CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?'+re.escape(table)+r'\s*\((.*?)\)\s*;', sql, re.I | re.S)
    row, = rows
    types = dict(re.findall(r'(?:^|,\s*)(\w+)\s+(TEXT|INTEGER|REAL|NUMERIC)', row.strip(), re.I))
    return dict(slug=meta["slug"], version=meta["version"], table=table,
                columns={k: types[k] for k in columns}, schema=sha256(sql.encode()).hexdigest(), archive=digest)


def build(projects):
    out = {}
    for n, (line, evidence) in enumerate(zip(DESIGN.read_text('utf8').splitlines(), EVIDENCE, strict=True), 1):
        pair, _, fields, negative = line.split('|')
        slug, target = pair.split()
        destination = "FL-" + target
        source, local, guard, blocker = evidence.split('|')
        table, *columns = source.split()
        extra = {"food-orders":"FoodOrders", "dog-walking":"DogWalking"}.get(slug)
        folder = projects / extra / "pack" if extra else API / "resources/softn-packs" / slug
        left = inspect(folder, table, columns)
        right = inspect(projects / destination / "pack", local, ["id"])
        if left["slug"] != slug or not right["slug"].startswith(destination.lower() + '-'):
            raise ValueError('Required endpoint changed for '+slug)
        out[f'X{n:03}'] = dict(source=slug, destination=destination, fields=fields.split(','), negative=negative,
                              versions=dict(source=left["version"], destination=right["version"]),
                              evidence=dict(source=left, destination=right), guard=guard, blocker=blocker)
    return out


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--projects", type=Path, required=True, help="Local reviewed app sources")
    parser.add_argument("--check", action="store_true")
    args = parser.parse_args()
    data = build(args.projects.resolve())
    payload = (json.dumps(data, ensure_ascii=False, indent=2)+"\n").encode()
    if args.check:
        if DEST.read_bytes().replace(b'\r\n', b'\n') != payload:
            raise ValueError("X endpoint drift. Recheck each changed schema before releasing.")
    else:
        DEST.write_bytes(payload)
    print(len(data), "review proposals inspected. Zero released or granted.")
