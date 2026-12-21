# Gate arrival lookup

C062 shows an arrival recorded in Warehouse Loading Dock Appointments from an independently installed Freight Consolidation departure. Both original 1.0.0 applications remain standalone. The connection cannot change booking status, authorise loading or dispatch a truck.

From Warehouse Loading Dock Appointments, open **Manage connections → Gate arrival**. Confirm the site, choose the arrived outbound booking and pick a planning or loading departure. Verify the booking is for that departure. The apps have no shared shipment identifier, so this confirmation is essential. Set the site time zone and an expiry, preview and connect. View the result from the receiving freight app.

The host requires an exact warehouse and origin depot name, an active matching route and the same local date. It verifies a single non-demo arrival event against the booking’s arrival clock, current arrived status, active bay and active carrier. Concurrent mappings of the same arrival to another departure are refused. Missing, duplicated or changed evidence fails closed. A booked vehicle that has already advanced to the bay is outside this lookup.

The owner grants both lookup and handoff. Only an opaque booking reference scoped to the link revision, the arrived status and the verified instant reach the receiving view. The time zone resolves the local clock. A clock gap, repeated wall time or future arrival cannot be inferred. No notes, gate passes, order numbers, licence plates, carrier contacts, driver names or costs are shared. Disconnecting removes live access and retains the host audit.

Run `tests/Integration/GateArrivalTest.php` and `tests/Integration/DispatchRoutesTest.php` with the original staged catalogue and `FORMLOGIC_SPECIALIST_PROJECTS=1` via [the isolated test runner](README.md).
