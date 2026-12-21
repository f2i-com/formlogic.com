# FormLogic app directory | 250 app contracts
Each route is optional and one-way. Tables are design hints. Read the master specification before implementation.

## FL-001 · Equipment Hire & Rental Management

Equipment hire & lending · `fl-001-equipment-hire`

**Preserve this rule.** Returning two of three drills releases only two for another hire.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C001 | From FL-243 · Business Asset Register & QR Labels | Look up hire fleet | Lookup | asset_ref, serial_no, location_ref |
| C002 | To FL-097 · Machine Maintenance & Spare Parts Planning | Request repair after failed return check | Propose | asset_ref, fault_code, inspected_at |
| C003 | To FL-250 · Small Business Job Profitability Review | Attribute approved hire cost to job | Finance | job_ref, charge_minor, currency |
| C004 | From FL-002 · Party Hire Package Planning | Request stock for kit reservation | Propose | kit_ref, component_ref, quantity, start_at, end_at, unit |
| C248 | From FL-197 · Photo Booth Hire & Event Templates | Request booth equipment | Propose | event_ref, equipment_ref, start_at, end_at |
| C303 | To FL-033 · Courier Dispatch & Proof of Delivery | Dispatch issued equipment | Propose | booking_ref, asset_ref, delivery_at |
| C304 | To FL-247 · Customer Warranty & Return Authorisations | Review supplier warranty | Propose | asset_ref, inspection_ref, fault_code |

## FL-002 · Party Hire Package Planning

Equipment hire & lending · `fl-002-party-hire-packages`

**Preserve this rule.** Two packages sharing the last marquee cannot both be confirmed.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C004 | To FL-001 · Equipment Hire & Rental Management | Request stock for kit reservation | Propose | kit_ref, component_ref, quantity, start_at, end_at, unit |
| C005 | To FL-033 · Courier Dispatch & Proof of Delivery | Stage outbound party kit | Propose | load_ref, stop_ref, window_at, piece_count |
| C247 | From FL-196 · Party Entertainment Enquiries & Performer Scheduling | Reserve party props | Propose | booking_ref, kit_ref, start_at, end_at |
| C305 | To FL-188 · Community Hall Recurring User Administration | Show event delivery window | Lookup | booking_ref, space_ref, start_at, end_at |

## FL-003 · Camera & Lens Rental Checkout

Equipment hire & lending · `fl-003-camera-lens-rental`

**Preserve this rule.** A substituted lens retains its own issue and return history.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C006 | To FL-243 · Business Asset Register & QR Labels | Propose gear custody change | Propose | gear_ref, production_ref, due_at |
| C007 | From FL-202 · Photography Session & Image Selection | Request shoot kit | Propose | shoot_ref, start_at, end_at, kit_ref |
| C306 | To FL-243 · Business Asset Register & QR Labels | Register camera gear | Propose | gear_ref, model_code, serial_no |

## FL-004 · Costume Hire & Fitting Reservations

Equipment hire & lending · `fl-004-costume-hire`

**Preserve this rule.** A costume awaiting cleaning cannot appear as ready for pickup.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C008 | To FL-082 · Laundry & Dry Cleaning Order Tracking | Queue garment cleaning | Propose | garment_ref, service_code, due_at |
| C009 | From FL-161 · Dance School Enrolments & Costumes | Request costume sizes | Restricted | costume_ref, size_code, quantity, due_at, unit |
| C307 | To FL-245 · Business Appointment Cancellation Waitlist | Offer cancelled fitting | Restricted | slot_ref, start_at, duration_min |

## FL-005 · Trailer Hire & Depot Returns

Equipment hire & lending · `fl-005-trailer-hire`

**Preserve this rule.** A one-way return moves availability to the receiving depot exactly once.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C010 | To FL-239 · Work Vehicle Pool Reservations | Request tow vehicle | Propose | trailer_ref, depot_ref, start_at, end_at |
| C011 | From FL-031 · Removalist Quotes & Moving Inventories | Reserve trailer for move | Propose | move_ref, depot_ref, trailer_type, start_at, end_at |

## FL-006 · Portable Toilet Hire & Servicing

Equipment hire & lending · `fl-006-portable-toilet-hire`

**Preserve this rule.** A blocked site creates a revisit without marking the unit serviced.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C012 | To FL-121 · Commercial Waste Collection Exceptions | Schedule contracted waste stop | Propose | site_ref, unit_ref, service_date, service_code |
| C308 | To FL-248 · Multi-Branch Opening & Closing Checklists | Schedule placement checks | Propose | site_ref, unit_ref, due_date |

## FL-007 · Scaffolding Hire & Quantity Reconciliation

Equipment hire & lending · `fl-007-scaffolding-hire`

**Preserve this rule.** Returning 15 of 40 frames leaves 25 on hire.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C013 | To FL-035 · Freight Consolidation & Pallet Allocation | Consolidate scaffold shipment | Propose | site_ref, component_ref, quantity, dispatch_date, unit |
| C014 | To FL-030 · Progress Claims & Retention Tracking | Prepare measured hire claim | Finance | package_ref, quantity, unit, period_ref |
| C309 | To FL-250 · Small Business Job Profitability Review | Allocate approved adjustment | Finance | job_ref, adjustment_ref, amount_minor, currency |

## FL-008 · Community Toy & Game Library

Equipment hire & lending · `fl-008-community-toy-library`

**Preserve this rule.** A missing piece keeps the box unavailable until a volunteer clears it.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C015 | To FL-249 · Supplier Catalogue & Reorder Comparison | Replace missing toy parts | Propose | piece_ref, box_ref, quantity, unit |
| C016 | To FL-244 · Customer Order Pickup & Collection Queue | Stage reserved toy box | Restricted | hold_ref, box_ref, ready_at |
| C310 | From FL-181 · Club Membership & Renewal Administration | Verify household eligibility | Restricted | member_ref, active_flag |

## FL-009 · Portable Building & Site Office Hire

Equipment hire & lending · `fl-009-portable-building-hire`

**Preserve this rule.** Extending an installed cabin flags a clash with its next delivery.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C017 | To FL-035 · Freight Consolidation & Pallet Allocation | Plan cabin transport | Propose | cabin_ref, origin_ref, destination_ref, move_date |
| C018 | To FL-246 · Recurring Service Contract Renewals | Track cabin renewal | Finance | contract_ref, site_ref, end_date |

## FL-010 · Musical Instrument Rental & Repairs

Equipment hire & lending · `fl-010-musical-instrument-rental`

**Preserve this rule.** A loaner issued during repair never creates a second rental fee.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C019 | To FL-097 · Machine Maintenance & Spare Parts Planning | Request instrument repair | Propose | instrument_ref, fault_code, due_at |
| C020 | To FL-246 · Recurring Service Contract Renewals | Flag rental expiry | Finance | rental_ref, instrument_ref, end_date |
| C311 | To FL-243 · Business Asset Register & QR Labels | Register instrument | Propose | instrument_ref, serial_no |
| C400 | From FL-163 · Music Teacher Practice & Recital Planner | Request recital instrument stock | Restricted | instrument_type, quantity, start_at, end_at, unit |

## FL-011 · Pool Service Rounds & Customer Reports

Trades & home services · `fl-011-pool-service-rounds`

**Preserve this rule.** Skipping a visit preserves the reason and schedules no product charge.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C021 | To FL-249 · Supplier Catalogue & Reorder Comparison | Replenish pool supplies | Propose | product_ref, quantity, unit |
| C022 | To FL-250 · Small Business Job Profitability Review | Cost completed service time | Finance | job_ref, duration_min, service_date |

## FL-012 · Lawn Mowing & Garden Maintenance

Trades & home services · `fl-012-lawn-mowing`

**Preserve this rule.** Moving one rainy Tuesday leaves the next fortnightly visit unchanged.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C023 | To FL-242 · Online Quotes & Customer Option Selection | Quote optional garden work | Propose | property_ref, service_code, quantity, unit |
| C024 | To FL-231 · Staff Rostering & Shift Swaps | Staff mowing round | Propose | cycle_ref, service_date, duration_min, role_ref |

## FL-013 · Electrical Contractor Job & Circuit Records

Trades & home services · `fl-013-electrical-contractor`

**Preserve this rule.** Renaming a circuit preserves its label on an earlier exported visit.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C025 | To FL-028 · Construction Handover & Defect Closure | Attach issued board revision | Propose | site_ref, board_ref, revision_ref, issued_at |
| C026 | To FL-234 · Timesheet Approval & Project Cost Allocation | Draft site timesheet | Propose | job_ref, work_date, duration_min |
| C178 | From FL-127 · Solar Installation Enquiries & Proposal Tracking | Stage electrical site setup | Propose | site_ref, proposal_ref, array_ref, approved_at |

## FL-014 · Pest Control Visit & Treatment History

Trades & home services · `fl-014-pest-control-visits`

**Preserve this rule.** An inaccessible zone remains outstanding on the next visit sheet.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C027 | To FL-052 · Strata Requests & Committee Decisions | Escalate common property pest issue | Propose | site_ref, zone_ref, action_code, due_date |
| C028 | To FL-246 · Recurring Service Contract Renewals | Show service renewal context | Lookup | site_ref, service_code, next_date |

## FL-015 · Window Cleaning Quotes & Recurring Jobs

Trades & home services · `fl-015-window-cleaning-quotes`

**Preserve this rule.** Selecting exterior only removes internal labour from every repeat visit.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C029 | To FL-242 · Online Quotes & Customer Option Selection | Offer window package | Finance | quote_ref, property_ref, price_minor, currency |
| C030 | To FL-231 · Staff Rostering & Shift Swaps | Staff cleaning run | Propose | round_ref, start_at, duration_min |

## FL-016 · Air Conditioning Service & Warranty Register

Trades & home services · `fl-016-air-conditioning-service`

**Preserve this rule.** Replacing an indoor unit leaves the original outdoor history intact.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C031 | To FL-243 · Business Asset Register & QR Labels | Register commissioned unit | Propose | unit_ref, model_code, serial_no, site_ref |
| C032 | To FL-247 · Customer Warranty & Return Authorisations | Review potential warranty claim | Propose | unit_ref, warranty_ref, fault_code |
| C312 | To FL-246 · Recurring Service Contract Renewals | Propose next service | Propose | unit_ref, service_date, next_date |

## FL-017 · Locksmith Key Order & Collection Register

Trades & home services · `fl-017-locksmith-key-register`

**Preserve this rule.** A revoked collector cannot complete an outstanding collection.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C033 | To FL-054 · Physical Key Register & Borrowing | Register released key stock | Restricted | key_ref, release_ref, quantity, unit |

## FL-018 · House Painting Estimates & Colour Schedules

Trades & home services · `fl-018-house-painting-estimates`

**Preserve this rule.** Changing a bedroom finish flags only the affected lines for approval.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C034 | To FL-242 · Online Quotes & Customer Option Selection | Build room finish option | Finance | room_ref, finish_code, area_qty, unit, price_minor, currency |
| C313 | To FL-021 · Builder Selection & Allowance Approvals | Review paint selection | Propose | room_ref, finish_code, revision_ref |

## FL-019 · Solar Panel Cleaning & Site Portfolio

Trades & home services · `fl-019-solar-panel-cleaning`

**Preserve this rule.** Cleaning one of two arrays leaves the other on the due list.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C035 | To FL-127 · Solar Installation Enquiries & Proposal Tracking | Show last array clean | Lookup | site_ref, array_ref, service_date |
| C036 | To FL-250 · Small Business Job Profitability Review | Allocate cleaning time | Finance | job_ref, visit_ref, duration_min |

## FL-020 · Fence Installation Quotes & Materials

Trades & home services · `fl-020-fence-installation-quotes`

**Preserve this rule.** Two adjoining runs count their common corner post only once.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C037 | To FL-249 · Supplier Catalogue & Reorder Comparison | Compare fence materials | Propose | component_ref, quantity, unit |
| C038 | To FL-242 · Online Quotes & Customer Option Selection | Offer fence run | Finance | estimate_ref, length_qty, unit, price_minor, currency |

## FL-021 · Builder Selection & Allowance Approvals

Building, design & construction · `fl-021-builder-selections`

**Preserve this rule.** A $650 selection against $500 shows a $150 upgrade.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C039 | To FL-025 · Cabinetmaking Cut Lists & Workshop Jobs | Stage approved cabinetry | Propose | project_ref, room_ref, choice_ref, revision_ref |
| C040 | To FL-026 · Flooring Measurement & Roll Allocation | Plan chosen flooring | Propose | room_ref, material_ref, approved_at |
| C041 | From FL-022 · Architectural Drawing Issue Register | Show current room drawings | Lookup | drawing_ref, revision_ref, project_ref, issued_at |
| C313 | From FL-018 · House Painting Estimates & Colour Schedules | Review paint selection | Propose | room_ref, finish_code, revision_ref |
| C314 | To FL-228 · Interior Design Furniture & Finish Procurement | Source selected furnishing | Propose | room_ref, product_ref, quantity, unit |

## FL-022 · Architectural Drawing Issue Register

Building, design & construction · `fl-022-architectural-drawing-register`

**Preserve this rule.** A later revision never changes an already issued sheet list.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C041 | To FL-021 · Builder Selection & Allowance Approvals | Show current room drawings | Lookup | drawing_ref, revision_ref, project_ref, issued_at |
| C042 | To FL-028 · Construction Handover & Defect Closure | Review handover drawing issue | Propose | drawing_ref, revision_ref, issue_ref |
| C052 | From FL-029 · Survey Field Records & Deliverable Tracking | Review survey issue | Propose | parcel_ref, survey_ref, revision_ref, issued_at |
| C315 | To FL-229 · Tender Response & Submission Coordination | Show approved drawing reference | Lookup | drawing_ref, revision_ref |

## FL-023 · Subcontractor Tender Comparison

Building, design & construction · `fl-023-subcontractor-tenders`

**Preserve this rule.** A missing line appears as unpriced rather than a zero bid.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C043 | To FL-229 · Tender Response & Submission Coordination | Draft bid response only for invited work | Propose | package_ref, scope_ref, closing_at |
| C044 | To FL-030 · Progress Claims & Retention Tracking | Set up awarded package | Finance | awarded_bid_ref, package_ref, amount_minor, currency |
| C086 | From FL-052 · Strata Requests & Committee Decisions | Prepare approved strata tender | Propose | building_ref, decision_ref, scope_ref, due_date |
| C316 | To FL-250 · Small Business Job Profitability Review | Budget accepted subcontract | Finance | job_ref, bid_ref, amount_minor, currency |

## FL-024 · Concrete Pour Bookings & Docket Reconciliation

Building, design & construction · `fl-024-concrete-pour-bookings`

**Preserve this rule.** Re-entering the same supplier docket cannot increase the received volume.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C045 | To FL-030 · Progress Claims & Retention Tracking | Review delivered concrete against claim | Finance | contract_ref, docket_ref, volume_qty, unit |
| C046 | To FL-035 · Freight Consolidation & Pallet Allocation | Request inbound truck capacity | Propose | site_ref, slot_ref, start_at, truck_count |

## FL-025 · Cabinetmaking Cut Lists & Workshop Jobs

Building, design & construction · `fl-025-cabinetmaking-cut-lists`

**Preserve this rule.** Panels with different grain directions remain separate cut-list lines.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C039 | From FL-021 · Builder Selection & Allowance Approvals | Stage approved cabinetry | Propose | project_ref, room_ref, choice_ref, revision_ref |
| C047 | To FL-034 · Furniture Delivery & Assembly Coordination | Arrange cabinet delivery | Propose | job_ref, pack_ref, piece_count, ready_at |
| C317 | To FL-092 · Bill of Materials & Product Costing | Draft panel requirement | Propose | panel_ref, material_ref, quantity, unit |

## FL-026 · Flooring Measurement & Roll Allocation

Building, design & construction · `fl-026-flooring-roll-allocation`

**Preserve this rule.** A cut cannot be wider than the selected roll.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C040 | From FL-021 · Builder Selection & Allowance Approvals | Plan chosen flooring | Propose | room_ref, material_ref, approved_at |
| C048 | To FL-250 · Small Business Job Profitability Review | Allocate flooring consumption | Finance | job_ref, material_ref, length_qty, unit |

## FL-027 · Roofing Quotes & Sheet Orders

Building, design & construction · `fl-027-roofing-quotes`

**Preserve this rule.** A colour change updates the draft order while preserving the accepted quote.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C049 | To FL-249 · Supplier Catalogue & Reorder Comparison | Compare sheet suppliers | Propose | sheet_ref, quantity, unit |
| C050 | To FL-242 · Online Quotes & Customer Option Selection | Package roofing estimate | Finance | quote_ref, roof_ref, price_minor, currency |

## FL-028 · Construction Handover & Defect Closure

Building, design & construction · `fl-028-construction-handover`

**Preserve this rule.** An unresolved reopened defect prevents a clean completion report.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C025 | From FL-013 · Electrical Contractor Job & Circuit Records | Attach issued board revision | Propose | site_ref, board_ref, revision_ref, issued_at |
| C042 | From FL-022 · Architectural Drawing Issue Register | Review handover drawing issue | Propose | drawing_ref, revision_ref, issue_ref |
| C051 | To FL-052 · Strata Requests & Committee Decisions | Lodge communal defect | Propose | property_ref, room_ref, defect_code, priority_code |
| C087 | From FL-053 · Rental Property Condition Inspections | Review inspection defect | Propose | property_ref, fixture_ref, condition_code, inspected_at |
| C318 | To FL-231 · Staff Rostering & Shift Swaps | Roster defect repair | Propose | assignment_ref, role_ref, due_at, duration_min |

## FL-029 · Survey Field Records & Deliverable Tracking

Building, design & construction · `fl-029-survey-field-records`

**Preserve this rule.** An absent required observation file blocks the ready-for-drafting status.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C052 | To FL-022 · Architectural Drawing Issue Register | Review survey issue | Propose | parcel_ref, survey_ref, revision_ref, issued_at |
| C053 | To FL-100 · Factory Tooling & Calibration Register | Request survey gauge check | Propose | instrument_ref, check_due_date |

## FL-030 · Progress Claims & Retention Tracking

Building, design & construction · `fl-030-progress-claims-retention`

**Preserve this rule.** A cumulative $8,000 claim after $5,000 approved requests only $3,000 more before adjustments.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C014 | From FL-007 · Scaffolding Hire & Quantity Reconciliation | Prepare measured hire claim | Finance | package_ref, quantity, unit, period_ref |
| C044 | From FL-023 · Subcontractor Tender Comparison | Set up awarded package | Finance | awarded_bid_ref, package_ref, amount_minor, currency |
| C045 | From FL-024 · Concrete Pour Bookings & Docket Reconciliation | Review delivered concrete against claim | Finance | contract_ref, docket_ref, volume_qty, unit |
| C054 | To FL-250 · Small Business Job Profitability Review | Reconcile approved progress value | Finance | job_ref, claim_ref, approved_minor, currency |
| C319 | To FL-246 · Recurring Service Contract Renewals | Review retention reminder | Finance | contract_ref, release_date |

## FL-031 · Removalist Quotes & Moving Inventories

Removals, freight & delivery · `fl-031-removalist-quotes`

**Preserve this rule.** Adding a second sofa updates estimated volume and the loading list together.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C011 | To FL-005 · Trailer Hire & Depot Returns | Reserve trailer for move | Propose | move_ref, depot_ref, trailer_type, start_at, end_at |
| C055 | To FL-242 · Online Quotes & Customer Option Selection | Issue move quote draft | Finance | move_ref, quote_ref, price_minor, currency |
| C065 | From FL-038 · Mobile Storage Container Tracking | Request container move | Propose | container_ref, collection_ref, delivery_ref, move_date |
| C320 | To FL-040 · Freight Damage & Shortage Claims | Investigate moving damage | Propose | move_ref, handover_ref, exception_code |

## FL-032 · Skip Bin Hire & Collection Scheduling

Removals, freight & delivery · `fl-032-skip-bin-hire`

**Preserve this rule.** An exchange closes the old placement and opens the new one atomically.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C056 | To FL-121 · Commercial Waste Collection Exceptions | Schedule bin collection | Propose | bin_ref, site_ref, window_at |
| C057 | To FL-250 · Small Business Job Profitability Review | Allocate disposal fee | Finance | job_ref, docket_ref, fee_minor, currency |

## FL-033 · Courier Dispatch & Proof of Delivery

Removals, freight & delivery · `fl-033-courier-dispatch-pod`

**Preserve this rule.** A missing parcel leaves the consignment partially delivered.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C005 | From FL-002 · Party Hire Package Planning | Stage outbound party kit | Propose | load_ref, stop_ref, window_at, piece_count |
| C058 | To FL-040 · Freight Damage & Shortage Claims | Investigate damaged delivery attempt | Propose | consignment_ref, attempt_ref, exception_code, occurred_at |
| C104 | From FL-068 · Hotel Lost Property & Guest Claims | Dispatch released property | Restricted | item_ref, release_ref, parcel_count |
| C107 | From FL-071 · Bakery Wholesale Orders & Production Runs | Dispatch bakery order | Propose | order_ref, route_ref, pack_count, ready_at |
| C112 | From FL-074 · Meal Preparation Subscriptions & Packing | Stage chilled run | Propose | box_ref, route_ref, chilled_flag, dispatch_date |
| C124 | From FL-083 · Florist Orders & Timed Deliveries | Route flower delivery | Propose | order_ref, route_ref, window_at, fragile_flag |
| C194 | From FL-143 · Dental Laboratory Case & Courier Tracking | Route sealed lab parcel | Restricted | dispatch_ref, clinic_ref, parcel_count, ready_at |
| C238 | From FL-187 · Charity Donation Sorting & Distribution | Route donation pickup | Restricted | pickup_ref, parcel_count, window_at |
| C240 | From FL-189 · Fundraising Pledges & Sponsorship Benefits | Dispatch benefit after clearance | Restricted | fulfilment_ref, parcel_count |
| C303 | From FL-001 · Equipment Hire & Rental Management | Dispatch issued equipment | Propose | booking_ref, asset_ref, delivery_at |
| C321 | To FL-035 · Freight Consolidation & Pallet Allocation | Track delivery proof | Lookup | consignment_ref, receipt_ref, delivered_at |
| C347 | From FL-075 · Butcher Cut Sheets & Customer Collections | Dispatch authorised chilled order | Propose | order_ref, pack_count, window_at |
| C360 | From FL-098 · Warehouse Picking & Bin Replenishment | Dispatch completed pick | Propose | order_ref, parcel_count, ready_at |
| C377 | From FL-123 · Reusable Building Materials Salvage | Collect released salvage | Propose | item_ref, collection_ref, window_at |
| C427 | From FL-206 · Art Gallery Exhibitions & Consignments | Dispatch released artwork | Propose | work_ref, parcel_count, fragile_flag |
| C449 | From FL-247 · Customer Warranty & Return Authorisations | Dispatch authorised return | Propose | shipment_ref, parcel_count, pickup_at |

## FL-034 · Furniture Delivery & Assembly Coordination

Removals, freight & delivery · `fl-034-furniture-delivery-assembly`

**Preserve this rule.** A missing tabletop keeps its assembly task off the completed list.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C047 | From FL-025 · Cabinetmaking Cut Lists & Workshop Jobs | Arrange cabinet delivery | Propose | job_ref, pack_ref, piece_count, ready_at |
| C059 | To FL-040 · Freight Damage & Shortage Claims | Open furniture discrepancy | Propose | order_ref, item_ref, exception_code |
| C095 | From FL-060 · Property Styling & Furniture Staging | Deliver staging pieces | Propose | property_ref, piece_ref, room_ref, window_at |
| C280 | From FL-228 · Interior Design Furniture & Finish Procurement | Arrange furniture installation | Propose | order_ref, room_ref, item_ref, delivery_date |
| C322 | To FL-036 · Warehouse Loading Dock Appointments | Request delivery bay | Propose | order_ref, start_at, end_at |

## FL-035 · Freight Consolidation & Pallet Allocation

Removals, freight & delivery · `fl-035-freight-consolidation`

**Preserve this rule.** Assigning the last position prevents a second allocation to that position.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C013 | From FL-007 · Scaffolding Hire & Quantity Reconciliation | Consolidate scaffold shipment | Propose | site_ref, component_ref, quantity, dispatch_date, unit |
| C017 | From FL-009 · Portable Building & Site Office Hire | Plan cabin transport | Propose | cabin_ref, origin_ref, destination_ref, move_date |
| C046 | From FL-024 · Concrete Pour Bookings & Docket Reconciliation | Request inbound truck capacity | Propose | site_ref, slot_ref, start_at, truck_count |
| C060 | To FL-036 · Warehouse Loading Dock Appointments | Reserve dock capacity | Propose | departure_ref, carrier_ref, pallet_count, eta_at |
| C061 | To FL-037 · Reusable Pallet & Crate Exchange | Reconcile pallet custody | Propose | pallet_ref, consignment_ref, quantity, unit |
| C062 | From FL-036 · Warehouse Loading Dock Appointments | Show gate arrival | Lookup | booking_ref, gate_status, occurred_at |
| C152 | From FL-110 · Shearing Shed Team & Bale Records | Consolidate wool dispatch | Propose | dispatch_ref, bale_count, weight_qty, unit |
| C321 | From FL-033 · Courier Dispatch & Proof of Delivery | Track delivery proof | Lookup | consignment_ref, receipt_ref, delivered_at |

## FL-036 · Warehouse Loading Dock Appointments

Removals, freight & delivery · `fl-036-loading-dock-appointments`

**Preserve this rule.** A delayed truck cannot silently displace the next confirmed appointment.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C060 | From FL-035 · Freight Consolidation & Pallet Allocation | Reserve dock capacity | Propose | departure_ref, carrier_ref, pallet_count, eta_at |
| C062 | To FL-035 · Freight Consolidation & Pallet Allocation | Show gate arrival | Lookup | booking_ref, gate_status, occurred_at |
| C322 | From FL-034 · Furniture Delivery & Assembly Coordination | Request delivery bay | Propose | order_ref, start_at, end_at |
| C323 | To FL-237 · Workplace Visitor & Contractor Sign-In | Prepare carrier access | Restricted | booking_ref, carrier_ref, start_at, end_at |

## FL-037 · Reusable Pallet & Crate Exchange

Removals, freight & delivery · `fl-037-pallet-crate-exchange`

**Preserve this rule.** Issuing 20 crates and receiving 14 increases the customer balance by six.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C061 | From FL-035 · Freight Consolidation & Pallet Allocation | Reconcile pallet custody | Propose | pallet_ref, consignment_ref, quantity, unit |
| C063 | To FL-040 · Freight Damage & Shortage Claims | Investigate pallet variance | Propose | docket_ref, container_ref, difference_qty, unit |
| C324 | To FL-098 · Warehouse Picking & Bin Replenishment | Reconcile container transfer | Propose | container_ref, bin_ref, quantity, unit |

## FL-038 · Mobile Storage Container Tracking

Removals, freight & delivery · `fl-038-mobile-storage-containers`

**Preserve this rule.** A container in transit cannot appear in two yard bays.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C064 | To FL-237 · Workplace Visitor & Contractor Sign-In | Pre-register authorised storage visit | Restricted | booking_ref, host_ref, window_at |
| C065 | To FL-031 · Removalist Quotes & Moving Inventories | Request container move | Propose | container_ref, collection_ref, delivery_ref, move_date |

## FL-039 · Newspaper & Subscription Delivery Rounds

Removals, freight & delivery · `fl-039-newspaper-delivery-rounds`

**Preserve this rule.** A holiday ending Friday restores the Saturday edition when subscribed.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C066 | To FL-220 · Shared Inbox Assignment & Response Review | Triage missed paper | Propose | route_ref, miss_ref, delivery_date |
| C325 | To FL-231 · Staff Rostering & Shift Swaps | Roster delivery run | Propose | run_ref, start_at, duration_min |

## FL-040 · Freight Damage & Shortage Claims

Removals, freight & delivery · `fl-040-freight-damage-claims`

**Preserve this rule.** A replacement carton reduces the shortage without recording a cash payment.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C058 | From FL-033 · Courier Dispatch & Proof of Delivery | Investigate damaged delivery attempt | Propose | consignment_ref, attempt_ref, exception_code, occurred_at |
| C059 | From FL-034 · Furniture Delivery & Assembly Coordination | Open furniture discrepancy | Propose | order_ref, item_ref, exception_code |
| C063 | From FL-037 · Reusable Pallet & Crate Exchange | Investigate pallet variance | Propose | docket_ref, container_ref, difference_qty, unit |
| C067 | To FL-225 · Insurance Claim Evidence Organisation | Prepare claim evidence index | Finance | claim_ref, consignment_ref, loss_minor, currency |
| C136 | From FL-094 · Product Batch & Lot Traceability | Show shipment trace | Lookup | shipment_ref, lot_ref, quantity, unit |
| C320 | From FL-031 · Removalist Quotes & Moving Inventories | Investigate moving damage | Propose | move_ref, handover_ref, exception_code |

## FL-041 · Car Detailing Bookings & Vehicle Inspections

Automotive & marine services · `fl-041-car-detailing-bookings`

**Preserve this rule.** Declining an extra removes its price and reserved bay time.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C068 | From FL-043 · Vehicle Sales Enquiries & Test Drives | Book pre-delivery detail | Propose | vehicle_ref, package_ref, due_at |
| C069 | To FL-242 · Online Quotes & Customer Option Selection | Offer approved detailing extras | Finance | vehicle_ref, extra_ref, amount_minor, currency |
| C330 | From FL-049 · Vehicle Auction Intake & Lot Release | Prepare auction detailing | Propose | lot_ref, vehicle_ref, due_at |

## FL-042 · Tyre Storage & Seasonal Changeovers

Automotive & marine services · `fl-042-tyre-storage-changeovers`

**Preserve this rule.** Moving a set frees its previous rack position immediately.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C070 | To FL-243 · Business Asset Register & QR Labels | Reconcile tyre location | Propose | set_ref, vehicle_ref, rack_ref, moved_at |
| C071 | From FL-239 · Work Vehicle Pool Reservations | Identify pool vehicle | Lookup | vehicle_ref, make_code, model_code |

## FL-043 · Vehicle Sales Enquiries & Test Drives

Automotive & marine services · `fl-043-vehicle-sales-enquiries`

**Preserve this rule.** A sold vehicle closes availability while keeping prior enquiry history.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C068 | To FL-041 · Car Detailing Bookings & Vehicle Inspections | Book pre-delivery detail | Propose | vehicle_ref, package_ref, due_at |
| C072 | To FL-049 · Vehicle Auction Intake & Lot Release | Nominate auction vehicle | Propose | vehicle_ref, model_code, year_no |
| C326 | To FL-242 · Online Quotes & Customer Option Selection | Prepare vehicle offer | Finance | vehicle_ref, offer_ref, amount_minor, currency |

## FL-044 · Panel Beating Estimates & Parts Tracking

Automotive & marine services · `fl-044-panel-beating-estimates-parts`

**Preserve this rule.** A delayed replacement door blocks the corresponding assembly stage.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C073 | To FL-225 · Insurance Claim Evidence Organisation | Index repair estimate | Finance | vehicle_ref, estimate_ref, amount_minor, currency |
| C074 | To FL-249 · Supplier Catalogue & Reorder Comparison | Compare approved replacement parts | Propose | part_ref, quantity, unit |
| C327 | To FL-091 · Small Factory Work Orders & Production Routing | Stage approved in-house fabrication | Propose | job_ref, part_ref, quantity, unit |

## FL-045 · Windscreen Replacement & Mobile Fitting

Automotive & marine services · `fl-045-windscreen-replacement`

**Preserve this rule.** Two vans cannot reserve the same final pane.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C075 | To FL-098 · Warehouse Picking & Bin Replenishment | Pick van parts | Propose | job_ref, part_ref, quantity, route_ref, unit |
| C076 | To FL-247 · Customer Warranty & Return Authorisations | Review incorrect glass supply | Propose | job_ref, part_ref, exception_code |

## FL-046 · Caravan Service & Accessory Installations

Automotive & marine services · `fl-046-caravan-service-accessories`

**Preserve this rule.** A substituted accessory requires approval before appearing as installed.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C077 | To FL-242 · Online Quotes & Customer Option Selection | Draft accessory quote | Finance | caravan_ref, quote_ref, amount_minor, currency |
| C078 | To FL-247 · Customer Warranty & Return Authorisations | Check installed component coverage | Lookup | component_ref, installed_date, warranty_ref |
| C328 | To FL-249 · Supplier Catalogue & Reorder Comparison | Source caravan parts | Propose | component_ref, quantity, unit |

## FL-047 · Marina Berth Allocation & Visitor Stays

Automotive & marine services · `fl-047-marina-berth-allocation`

**Preserve this rule.** A vessel wider than a berth is excluded from matching results.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C079 | To FL-048 · Boat Yard Haul-Out & Hardstand Bookings | Request berth lift | Propose | vessel_ref, berth_ref, window_at |
| C080 | From FL-048 · Boat Yard Haul-Out & Hardstand Bookings | Propose berth return | Propose | vessel_ref, space_ref, available_at |
| C340 | From FL-066 · Charter Boat Trip & Shared Seat Sales | Reserve vessel berth | Propose | vessel_ref, start_at, end_at |

## FL-048 · Boat Yard Haul-Out & Hardstand Bookings

Automotive & marine services · `fl-048-boat-yard-haul-out`

**Preserve this rule.** Deferring relaunch extends the space hold and flags the next conflict.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C079 | From FL-047 · Marina Berth Allocation & Visitor Stays | Request berth lift | Propose | vessel_ref, berth_ref, window_at |
| C080 | To FL-047 · Marina Berth Allocation & Visitor Stays | Propose berth return | Propose | vessel_ref, space_ref, available_at |
| C329 | To FL-231 · Staff Rostering & Shift Swaps | Roster yard lift | Propose | lift_ref, role_ref, start_at, end_at |

## FL-049 · Vehicle Auction Intake & Lot Release

Automotive & marine services · `fl-049-vehicle-auction-intake`

**Preserve this rule.** A below-reserve bid needs recorded vendor acceptance before release.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C072 | From FL-043 · Vehicle Sales Enquiries & Test Drives | Nominate auction vehicle | Propose | vehicle_ref, model_code, year_no |
| C081 | To FL-237 · Workplace Visitor & Contractor Sign-In | Pre-register authorised collector | Restricted | pass_ref, lot_ref, pickup_at |
| C330 | To FL-041 · Car Detailing Bookings & Vehicle Inspections | Prepare auction detailing | Propose | lot_ref, vehicle_ref, due_at |

## FL-050 · Motorcycle Group Ride Coordination

Automotive & marine services · `fl-050-motorcycle-group-ride`

**Preserve this rule.** A rider who transfers waves counts once in the overall total.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C082 | To FL-176 · Community Race Entries & Timing | Stage timed ride wave | Propose | ride_ref, wave_ref, start_at, capacity_count |
| C083 | To FL-182 · Volunteer Shift & Availability Coordination | Staff ride checkpoint | Propose | checkpoint_ref, role_ref, start_at, end_at |

## FL-051 · Self-Storage Unit Management

Property, strata & storage · `fl-051-self-storage-unit-management`

**Preserve this rule.** A vacated unit remains unavailable until its cleaning check is complete.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C084 | To FL-246 · Recurring Service Contract Renewals | Track storage expiry | Finance | agreement_ref, unit_ref, end_date |
| C085 | To FL-248 · Multi-Branch Opening & Closing Checklists | Schedule unit turnover check | Propose | unit_ref, inspection_ref, due_date |
| C331 | To FL-054 · Physical Key Register & Borrowing | Review move-in key issue | Restricted | unit_ref, agreement_ref, due_at |

## FL-052 · Strata Requests & Committee Decisions

Property, strata & storage · `fl-052-strata-requests-committee`

**Preserve this rule.** An ordinary owner cannot read another lot’s private notes.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C027 | From FL-014 · Pest Control Visit & Treatment History | Escalate common property pest issue | Propose | site_ref, zone_ref, action_code, due_date |
| C051 | From FL-028 · Construction Handover & Defect Closure | Lodge communal defect | Propose | property_ref, room_ref, defect_code, priority_code |
| C086 | To FL-023 · Subcontractor Tender Comparison | Prepare approved strata tender | Propose | building_ref, decision_ref, scope_ref, due_date |
| C177 | From FL-126 · Tree Inventory & Arborist Work Requests | Request common tree work | Propose | site_ref, tree_ref, request_ref, priority_code |
| C332 | From FL-053 · Rental Property Condition Inspections | Refer approved common defect | Restricted | property_ref, defect_code, inspected_at |
| C334 | From FL-057 · Commercial Lease Milestone Register | Raise building responsibility | Propose | premises_ref, task_ref, due_date |

## FL-053 · Rental Property Condition Inspections

Property, strata & storage · `fl-053-rental-property-inspections`

**Preserve this rule.** A later tenant comment never changes the original inspection text.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C087 | To FL-028 · Construction Handover & Defect Closure | Review inspection defect | Propose | property_ref, fixture_ref, condition_code, inspected_at |
| C332 | To FL-052 · Strata Requests & Committee Decisions | Refer approved common defect | Restricted | property_ref, defect_code, inspected_at |

## FL-054 · Physical Key Register & Borrowing

Property, strata & storage · `fl-054-physical-key-register`

**Preserve this rule.** A second borrower cannot check out a key already on loan.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C033 | From FL-017 · Locksmith Key Order & Collection Register | Register released key stock | Restricted | key_ref, release_ref, quantity, unit |
| C088 | To FL-236 · Employee Departure & Property Returns | Reconcile returned staff key | Restricted | key_ref, return_ref, returned_at |
| C331 | From FL-051 · Self-Storage Unit Management | Review move-in key issue | Restricted | unit_ref, agreement_ref, due_at |

## FL-055 · Coworking Desks & Meeting Room Credits

Property, strata & storage · `fl-055-coworking-desks-credits`

**Preserve this rule.** Cancelling an eligible reservation twice refunds its credits only once.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C089 | To FL-219 · Meeting Room AV Support & Equipment Checks | Request room AV check | Propose | room_ref, booking_ref, start_at, end_at |
| C333 | To FL-188 · Community Hall Recurring User Administration | Reserve linked event space | Propose | space_ref, start_at, end_at |

## FL-056 · Real Estate Open Home Follow-Up

Property, strata & storage · `fl-056-open-home-follow-up`

**Preserve this rule.** An attendee declining contact stays off the callback list.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C090 | To FL-220 · Shared Inbox Assignment & Response Review | Queue opted-in follow-up | Restricted | callback_ref, listing_ref, due_at |
| C091 | To FL-060 · Property Styling & Furniture Staging | Show staging deadline | Lookup | property_ref, listing_ref, open_at |

## FL-057 · Commercial Lease Milestone Register

Property, strata & storage · `fl-057-commercial-lease-milestones`

**Preserve this rule.** A draft renewal cannot overwrite dates on the active lease.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C092 | To FL-246 · Recurring Service Contract Renewals | Review lease notice | Finance | lease_ref, milestone_ref, due_date |
| C334 | To FL-052 · Strata Requests & Committee Decisions | Raise building responsibility | Propose | premises_ref, task_ref, due_date |

## FL-058 · Holiday Home Owner Expense Statements

Property, strata & storage · `fl-058-holiday-home-owner-statements`

**Preserve this rule.** A repair assigned to one property never reduces another owner’s balance.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C093 | To FL-065 · Holiday House Linen Exchange | Plan linen turnaround | Propose | property_ref, stay_ref, checkout_at, pack_count |
| C100 | From FL-065 · Holiday House Linen Exchange | Review linen loss expense | Finance | property_ref, pack_ref, amount_minor, currency |
| C335 | To FL-250 · Small Business Job Profitability Review | Attribute stay expense | Finance | job_ref, expense_ref, amount_minor, currency |

## FL-059 · Parking Space Permits & Visitor Bookings

Property, strata & storage · `fl-059-parking-permits-visitor-bookings`

**Preserve this rule.** A visitor cannot claim a permanently assigned resident bay.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C094 | To FL-237 · Workplace Visitor & Contractor Sign-In | Pre-register parking visit | Restricted | bay_ref, booking_ref, start_at, end_at |
| C289 | From FL-237 · Workplace Visitor & Contractor Sign-In | Request visitor bay | Restricted | visit_ref, bay_ref, start_at, end_at |

## FL-060 · Property Styling & Furniture Staging

Property, strata & storage · `fl-060-property-styling-staging`

**Preserve this rule.** Extending a staging period identifies any affected future reservation.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C091 | From FL-056 · Real Estate Open Home Follow-Up | Show staging deadline | Lookup | property_ref, listing_ref, open_at |
| C095 | To FL-034 · Furniture Delivery & Assembly Coordination | Deliver staging pieces | Propose | property_ref, piece_ref, room_ref, window_at |
| C336 | To FL-243 · Business Asset Register & QR Labels | Register styling inventory | Propose | piece_ref, location_ref |

## FL-061 · Caravan Park & Campsite Reservations

Accommodation, tourism & travel · `fl-061-caravan-park-reservations`

**Preserve this rule.** A long caravan cannot be allocated to a shorter site.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C096 | To FL-069 · Visitor Centre Local Booking Referrals | Request local activity voucher | Propose | booking_ref, operator_ref, guest_count, visit_date |
| C337 | To FL-248 · Multi-Branch Opening & Closing Checklists | Review site exception | Propose | site_ref, request_ref, priority_code |

## FL-062 · Hostel Bed Allocation & Room Turnover

Accommodation, tourism & travel · `fl-062-hostel-bed-allocation`

**Preserve this rule.** Blocking an entire room removes every bed for those nights.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C097 | To FL-065 · Holiday House Linen Exchange | Collect used linen | Propose | room_ref, linen_type, quantity, due_at, unit |
| C103 | From FL-067 · Group Retreat Rooming & Activity Planner | Request group bed block | Restricted | retreat_ref, room_type, bed_count, start_date, end_date |
| C338 | To FL-070 · Luggage Storage & Collection Tickets | Request baggage hold | Restricted | stay_ref, bag_count, pickup_at |

## FL-063 · Guided Tour Departures & Guest Lists

Accommodation, tourism & travel · `fl-063-guided-tour-departures`

**Preserve this rule.** A four-person group cannot take three remaining places without a split.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C098 | To FL-064 · Travel Agent Itinerary & Quote Builder | Show confirmed tour | Lookup | booking_ref, departure_ref, start_at, status |
| C105 | From FL-069 · Visitor Centre Local Booking Referrals | Review voucher booking | Propose | voucher_ref, departure_ref, party_count |
| C339 | To FL-182 · Volunteer Shift & Availability Coordination | Staff tour departure | Propose | departure_ref, role_ref, start_at, end_at |

## FL-064 · Travel Agent Itinerary & Quote Builder

Accommodation, tourism & travel · `fl-064-travel-agent-itinerary`

**Preserve this rule.** A traveller’s export excludes agency cost and margin fields.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C098 | From FL-063 · Guided Tour Departures & Guest Lists | Show confirmed tour | Lookup | booking_ref, departure_ref, start_at, status |
| C099 | To FL-066 · Charter Boat Trip & Shared Seat Sales | Request sailing seats | Propose | itinerary_ref, sailing_ref, seat_count |
| C101 | From FL-066 · Charter Boat Trip & Shared Seat Sales | Show sailing updates | Lookup | sailing_ref, departure_at, arrival_at, status |
| C342 | From FL-069 · Visitor Centre Local Booking Referrals | Find referral partner | Lookup | operator_ref, listing_ref |

## FL-065 · Holiday House Linen Exchange

Accommodation, tourism & travel · `fl-065-holiday-house-linen-exchange`

**Preserve this rule.** Changing a twin setup to a king recalculates the next linen pack.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C093 | From FL-058 · Holiday Home Owner Expense Statements | Plan linen turnaround | Propose | property_ref, stay_ref, checkout_at, pack_count |
| C097 | From FL-062 · Hostel Bed Allocation & Room Turnover | Collect used linen | Propose | room_ref, linen_type, quantity, due_at, unit |
| C100 | To FL-058 · Holiday Home Owner Expense Statements | Review linen loss expense | Finance | property_ref, pack_ref, amount_minor, currency |

## FL-066 · Charter Boat Trip & Shared Seat Sales

Accommodation, tourism & travel · `fl-066-charter-boat-seat-sales`

**Preserve this rule.** A private charter cannot displace existing confirmed seat bookings.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C099 | From FL-064 · Travel Agent Itinerary & Quote Builder | Request sailing seats | Propose | itinerary_ref, sailing_ref, seat_count |
| C101 | To FL-064 · Travel Agent Itinerary & Quote Builder | Show sailing updates | Lookup | sailing_ref, departure_at, arrival_at, status |
| C340 | To FL-047 · Marina Berth Allocation & Visitor Stays | Reserve vessel berth | Propose | vessel_ref, start_at, end_at |

## FL-067 · Group Retreat Rooming & Activity Planner

Accommodation, tourism & travel · `fl-067-group-retreat-planner`

**Preserve this rule.** A room change leaves workshop choices intact.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C102 | To FL-188 · Community Hall Recurring User Administration | Hold retreat space | Propose | retreat_ref, space_ref, start_at, end_at |
| C103 | To FL-062 · Hostel Bed Allocation & Room Turnover | Request group bed block | Restricted | retreat_ref, room_type, bed_count, start_date, end_date |
| C341 | To FL-078 · Restaurant Set Menu Preorders | Prepare retreat catering total | Restricted | session_ref, portions_count |

## FL-068 · Hotel Lost Property & Guest Claims

Accommodation, tourism & travel · `fl-068-hotel-lost-property`

**Preserve this rule.** A public claim screen never reveals the hidden identifying detail.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C104 | To FL-033 · Courier Dispatch & Proof of Delivery | Dispatch released property | Restricted | item_ref, release_ref, parcel_count |
| C106 | From FL-070 · Luggage Storage & Collection Tickets | Investigate unclaimed bag | Restricted | ticket_ref, location_ref, issue_date |

## FL-069 · Visitor Centre Local Booking Referrals

Accommodation, tourism & travel · `fl-069-visitor-centre-referrals`

**Preserve this rule.** An unconfirmed referral never appears as a completed booking.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C096 | From FL-061 · Caravan Park & Campsite Reservations | Request local activity voucher | Propose | booking_ref, operator_ref, guest_count, visit_date |
| C105 | To FL-063 · Guided Tour Departures & Guest Lists | Review voucher booking | Propose | voucher_ref, departure_ref, party_count |
| C342 | To FL-064 · Travel Agent Itinerary & Quote Builder | Find referral partner | Lookup | operator_ref, listing_ref |

## FL-070 · Luggage Storage & Collection Tickets

Accommodation, tourism & travel · `fl-070-luggage-storage-tickets`

**Preserve this rule.** Collecting one of three bags leaves two outstanding on the same ticket.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C106 | To FL-068 · Hotel Lost Property & Guest Claims | Investigate unclaimed bag | Restricted | ticket_ref, location_ref, issue_date |
| C338 | From FL-062 · Hostel Bed Allocation & Room Turnover | Request baggage hold | Restricted | stay_ref, bag_count, pickup_at |

## FL-071 · Bakery Wholesale Orders & Production Runs

Food production & hospitality · `fl-071-bakery-wholesale-orders`

**Preserve this rule.** An extra 12 rolls for Friday leaves the following Friday unchanged.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C107 | To FL-033 · Courier Dispatch & Proof of Delivery | Dispatch bakery order | Propose | order_ref, route_ref, pack_count, ready_at |
| C108 | From FL-072 · Custom Cake Orders & Design Approval | Plan approved cake production | Propose | cake_ref, design_ref, portions_count, due_at |
| C117 | From FL-078 · Restaurant Set Menu Preorders | Adjust existing bakery order | Propose | order_ref, product_ref, portions_count, due_at |
| C343 | To FL-094 · Product Batch & Lot Traceability | Trace bakery batch | Propose | batch_ref, product_ref, quantity, unit |
| C346 | From FL-074 · Meal Preparation Subscriptions & Packing | Adjust recurring bread quantity | Propose | order_ref, product_ref, portions_count, due_date |

## FL-072 · Custom Cake Orders & Design Approval

Food production & hospitality · `fl-072-custom-cake-orders`

**Preserve this rule.** A revised design invalidates its predecessor’s approval for production.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C108 | To FL-071 · Bakery Wholesale Orders & Production Runs | Plan approved cake production | Propose | cake_ref, design_ref, portions_count, due_at |
| C109 | To FL-244 · Customer Order Pickup & Collection Queue | Queue cake collection | Propose | order_ref, box_count, pickup_at |
| C344 | To FL-201 · Printing & Signage Proof Approvals | Print approved cake topper | Propose | design_ref, revision_ref, quantity, unit |

## FL-073 · Coffee Roastery Batch & Wholesale Orders

Food production & hospitality · `fl-073-coffee-roastery-batches`

**Preserve this rule.** A 9 kg output permits at most 36 full 250 g bags.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C110 | To FL-094 · Product Batch & Lot Traceability | Trace packaged coffee | Propose | roast_ref, lot_ref, quantity, unit |
| C111 | To FL-099 · Wholesale Price Lists & Customer Order Portal | Review wholesale fulfilment | Finance | order_ref, account_ref, product_ref, quantity, unit |
| C345 | To FL-098 · Warehouse Picking & Bin Replenishment | Show packed coffee available | Lookup | lot_ref, product_ref, weight_qty, unit |

## FL-074 · Meal Preparation Subscriptions & Packing

Food production & hospitality · `fl-074-meal-prep-subscriptions`

**Preserve this rule.** A paused week contributes no portions to the production total.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C112 | To FL-033 · Courier Dispatch & Proof of Delivery | Stage chilled run | Propose | box_ref, route_ref, chilled_flag, dispatch_date |
| C346 | To FL-071 · Bakery Wholesale Orders & Production Runs | Adjust recurring bread quantity | Propose | order_ref, product_ref, portions_count, due_date |

## FL-075 · Butcher Cut Sheets & Customer Collections

Food production & hospitality · `fl-075-butcher-cut-sheets`

**Preserve this rule.** Final pricing uses the recorded weight even when the estimate differs.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C113 | To FL-244 · Customer Order Pickup & Collection Queue | Queue prepared meat order | Propose | order_ref, pack_ref, ready_at |
| C347 | To FL-033 · Courier Dispatch & Proof of Delivery | Dispatch authorised chilled order | Propose | order_ref, pack_count, window_at |

## FL-076 · Market Stall Sales & Unsold Stock

Food production & hospitality · `fl-076-market-stall-sales`

**Preserve this rule.** Unsold stock returned to the store is excluded from wastage.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C114 | To FL-098 · Warehouse Picking & Bin Replenishment | Transfer market load | Propose | market_ref, product_ref, quantity, unit |
| C120 | From FL-080 · Reusable Cup Deposit & Return Management | Reconcile physical cups only | Propose | station_ref, product_ref, quantity, returned_at, unit |
| C348 | To FL-250 · Small Business Job Profitability Review | Attribute stall revenue | Finance | job_ref, market_ref, revenue_minor, currency |

## FL-077 · Community Supported Agriculture Box Orders

Food production & hospitality · `fl-077-csa-box-orders`

**Preserve this rule.** A donated box cannot also be recorded as collected by its subscriber.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C115 | To FL-094 · Product Batch & Lot Traceability | Trace box contents | Propose | harvest_ref, box_ref, product_ref, quantity, unit |
| C116 | To FL-244 · Customer Order Pickup & Collection Queue | Stage produce collection | Propose | box_ref, slot_ref, quantity, unit |
| C367 | From FL-107 · Farm Gate Egg Sales & Packing Register | Plan egg allocation | Propose | product_ref, carton_count, delivery_date |

## FL-078 · Restaurant Set Menu Preorders

Food production & hospitality · `fl-078-restaurant-set-menu-preorders`

**Preserve this rule.** Changing one main course reduces the old count and increases the new one.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C117 | To FL-071 · Bakery Wholesale Orders & Production Runs | Adjust existing bakery order | Propose | order_ref, product_ref, portions_count, due_at |
| C242 | From FL-191 · Wedding Seating & Guest Responses | Supply aggregate meal totals | Restricted | event_ref, meal_code, portions_count |
| C341 | From FL-067 · Group Retreat Rooming & Activity Planner | Prepare retreat catering total | Restricted | session_ref, portions_count |

## FL-079 · Food Truck Pitch & Prep Planning

Food production & hospitality · `fl-079-food-truck-pitch-prep`

**Preserve this rule.** Selling at two pitches on one day keeps the two margins separate.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C118 | To FL-192 · Festival Stallholder Applications & Site Allocation | Request pitch utilities | Propose | pitch_ref, power_qty, unit, arrival_at |
| C119 | To FL-250 · Small Business Job Profitability Review | Allocate pitch revenue | Finance | job_ref, revenue_minor, currency, service_date |
| C349 | To FL-249 · Supplier Catalogue & Reorder Comparison | Source forecast ingredients | Propose | ingredient_ref, quantity, unit |

## FL-080 · Reusable Cup Deposit & Return Management

Food production & hospitality · `fl-080-reusable-cup-deposit`

**Preserve this rule.** A numbered cup returned at a different stall can be refunded only once.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C120 | To FL-076 · Market Stall Sales & Unsold Stock | Reconcile physical cups only | Propose | station_ref, product_ref, quantity, returned_at, unit |
| C121 | To FL-192 · Festival Stallholder Applications & Site Allocation | Show cup return points | Lookup | station_ref, location_ref, open_at |

## FL-081 · Clothing Alterations & Fitting Orders

Retail & specialist shops · `fl-081-clothing-alterations-orders`

**Preserve this rule.** Collecting trousers leaves an unfinished jacket open on the ticket.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C122 | To FL-244 · Customer Order Pickup & Collection Queue | Stage finished alteration | Propose | garment_ref, order_ref, ready_at |
| C131 | From FL-089 · Bridal Boutique Orders & Dress Fittings | Request alteration fitting | Restricted | order_ref, garment_ref, fitting_at, due_date |
| C211 | From FL-160 · Made-to-Measure Suit Orders | Request suit alterations | Restricted | commission_ref, garment_ref, alteration_code, due_at |
| C350 | To FL-245 · Business Appointment Cancellation Waitlist | Offer cancelled alteration slot | Restricted | slot_ref, start_at, duration_min |

## FL-082 · Laundry & Dry Cleaning Order Tracking

Retail & specialist shops · `fl-082-laundry-dry-cleaning`

**Preserve this rule.** Receiving a bag from a contractor never duplicates its original tags.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C008 | From FL-004 · Costume Hire & Fitting Reservations | Queue garment cleaning | Propose | garment_ref, service_code, due_at |
| C123 | To FL-244 · Customer Order Pickup & Collection Queue | Locate ready laundry | Propose | order_ref, rail_ref, ready_at |
| C397 | From FL-159 · Fashion Sample Loans & Press Returns | Request sample cleaning | Propose | sample_ref, service_code, due_date |

## FL-083 · Florist Orders & Timed Deliveries

Retail & specialist shops · `fl-083-florist-orders-deliveries`

**Preserve this rule.** A gift enclosure never prints the purchaser’s invoice amount.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C124 | To FL-033 · Courier Dispatch & Proof of Delivery | Route flower delivery | Propose | order_ref, route_ref, window_at, fragile_flag |
| C148 | From FL-106 · Cut Flower Farm Harvest & Florist Orders | Confirm flower allocation | Propose | order_ref, variety_ref, stems_count, ready_at |
| C351 | To FL-106 · Cut Flower Farm Harvest & Florist Orders | Request stems | Propose | variety_ref, stems_count, due_date |

## FL-084 · Consignment Store Sales & Seller Payouts

Retail & specialist shops · `fl-084-consignment-store-payouts`

**Preserve this rule.** A refunded item is excluded from the next unpaid settlement.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C125 | To FL-206 · Art Gallery Exhibitions & Consignments | Reconcile artwork sale | Finance | work_ref, sale_ref, amount_minor, currency |
| C352 | To FL-250 · Small Business Job Profitability Review | Allocate consignment payout | Finance | job_ref, payout_ref, amount_minor, currency |

## FL-085 · Bicycle Shop Custom Build Orders

Retail & specialist shops · `fl-085-bicycle-custom-builds`

**Preserve this rule.** Changing a wheelset releases the previous reservation exactly once.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C126 | To FL-249 · Supplier Catalogue & Reorder Comparison | Source bicycle components | Propose | build_ref, component_ref, quantity, unit |
| C127 | To FL-242 · Online Quotes & Customer Option Selection | Offer build choices | Finance | build_ref, option_ref, amount_minor, currency |

## FL-086 · Jewellery Repairs & Valuables Intake

Retail & specialist shops · `fl-086-jewellery-repairs-valuables`

**Preserve this rule.** An item still signed out to a specialist cannot be released at the counter.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C128 | To FL-244 · Customer Order Pickup & Collection Queue | Stage repaired item without release | Restricted | packet_ref, ready_at |

## FL-087 · Independent Bookshop Special Orders

Retail & specialist shops · `fl-087-bookshop-special-orders`

**Preserve this rule.** Two arriving copies satisfy only the first two eligible requests.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C129 | To FL-249 · Supplier Catalogue & Reorder Comparison | Source special title | Propose | title_ref, isbn_no, quantity, unit |
| C353 | To FL-244 · Customer Order Pickup & Collection Queue | Stage held book | Propose | order_ref, title_ref, ready_at |

## FL-088 · Picture Framing Quotes & Workshop Orders

Retail & specialist shops · `fl-088-picture-framing-workshop`

**Preserve this rule.** Widening the mount changes the frame dimensions without resizing the artwork.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C130 | To FL-091 · Small Factory Work Orders & Production Routing | Cut framing stock | Propose | job_ref, profile_ref, length_qty, unit |
| C258 | From FL-206 · Art Gallery Exhibitions & Consignments | Request exhibition frame | Propose | work_ref, frame_type, width_qty, height_qty, unit |
| C354 | To FL-242 · Online Quotes & Customer Option Selection | Offer frame options | Finance | quote_ref, price_minor, currency |

## FL-089 · Bridal Boutique Orders & Dress Fittings

Retail & specialist shops · `fl-089-bridal-boutique-fittings`

**Preserve this rule.** Moving the wedding date flags impossible fittings without silently rebooking them.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C131 | To FL-081 · Clothing Alterations & Fitting Orders | Request alteration fitting | Restricted | order_ref, garment_ref, fitting_at, due_date |
| C355 | To FL-090 · Local Shop Lay-by & Instalment Tracking | Propose gown instalments | Finance | order_ref, amount_minor, currency |

## FL-090 · Local Shop Lay-by & Instalment Tracking

Retail & specialist shops · `fl-090-local-shop-layby`

**Preserve this rule.** A repeated receipt reference cannot reduce the balance twice.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C132 | To FL-244 · Customer Order Pickup & Collection Queue | Stage paid goods | Finance | plan_ref, goods_ref, release_at |
| C355 | From FL-089 · Bridal Boutique Orders & Dress Fittings | Propose gown instalments | Finance | order_ref, amount_minor, currency |

## FL-091 · Small Factory Work Orders & Production Routing

Manufacturing & supply · `fl-091-factory-work-orders-routing`

**Preserve this rule.** Rejected units cannot enter the finished stock count.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C130 | From FL-088 · Picture Framing Quotes & Workshop Orders | Cut framing stock | Propose | job_ref, profile_ref, length_qty, unit |
| C133 | To FL-094 · Product Batch & Lot Traceability | Trace accepted batch | Propose | batch_ref, product_ref, quantity, unit |
| C134 | From FL-092 · Bill of Materials & Product Costing | Select effective BOM | Lookup | product_ref, revision_ref, effective_date |
| C135 | From FL-093 · Custom Metal Fabrication Quoting | Start approved fabrication | Propose | job_ref, part_ref, quantity, due_date, unit |
| C142 | From FL-100 · Factory Tooling & Calibration Register | Show gauge hold | Lookup | gauge_ref, hold_status, effective_at |
| C252 | From FL-201 · Printing & Signage Proof Approvals | Queue approved print job | Propose | ticket_ref, proof_ref, revision_ref, quantity, unit |
| C327 | From FL-044 · Panel Beating Estimates & Parts Tracking | Stage approved in-house fabrication | Propose | job_ref, part_ref, quantity, unit |
| C356 | To FL-234 · Timesheet Approval & Project Cost Allocation | Draft factory timesheet | Propose | job_ref, operation_ref, duration_min |

## FL-092 · Bill of Materials & Product Costing

Manufacturing & supply · `fl-092-bill-of-materials-costing`

**Preserve this rule.** The editor rejects an assembly that eventually contains itself.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C134 | To FL-091 · Small Factory Work Orders & Production Routing | Select effective BOM | Lookup | product_ref, revision_ref, effective_date |
| C137 | From FL-095 · Supplier Sample & Specification Approval | Check approved specification | Lookup | component_ref, spec_ref, revision_ref, approved_at |
| C301 | From FL-249 · Supplier Catalogue & Reorder Comparison | Review supplier rate | Finance | component_ref, offer_ref, pack_qty, price_minor, currency, unit |
| C317 | From FL-025 · Cabinetmaking Cut Lists & Workshop Jobs | Draft panel requirement | Propose | panel_ref, material_ref, quantity, unit |
| C357 | To FL-093 · Custom Metal Fabrication Quoting | Price fabrication inputs | Finance | part_ref, revision_ref, unit_cost_minor, currency |

## FL-093 · Custom Metal Fabrication Quoting

Manufacturing & supply · `fl-093-metal-fabrication-quoting`

**Preserve this rule.** Quoting ten identical parts applies a shared setup cost once.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C135 | To FL-091 · Small Factory Work Orders & Production Routing | Start approved fabrication | Propose | job_ref, part_ref, quantity, due_date, unit |
| C357 | From FL-092 · Bill of Materials & Product Costing | Price fabrication inputs | Finance | part_ref, revision_ref, unit_cost_minor, currency |

## FL-094 · Product Batch & Lot Traceability

Manufacturing & supply · `fl-094-product-batch-traceability`

**Preserve this rule.** Searching a mixed batch returns all contributing lots and only linked shipments.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C110 | From FL-073 · Coffee Roastery Batch & Wholesale Orders | Trace packaged coffee | Propose | roast_ref, lot_ref, quantity, unit |
| C115 | From FL-077 · Community Supported Agriculture Box Orders | Trace box contents | Propose | harvest_ref, box_ref, product_ref, quantity, unit |
| C133 | From FL-091 · Small Factory Work Orders & Production Routing | Trace accepted batch | Propose | batch_ref, product_ref, quantity, unit |
| C136 | To FL-040 · Freight Damage & Shortage Claims | Show shipment trace | Lookup | shipment_ref, lot_ref, quantity, unit |
| C138 | From FL-096 · Packaging Label Version Control | Check effective label | Lookup | product_ref, label_ref, revision_ref, effective_date |
| C144 | From FL-102 · Orchard Picking & Bin Traceability | Trace graded fruit | Propose | bin_ref, block_ref, harvest_date, weight_qty, unit |
| C147 | From FL-105 · Beekeeping Apiary & Honey Extraction Records | Trace honey batch | Propose | batch_ref, harvest_ref, weight_qty, unit |
| C149 | From FL-107 · Farm Gate Egg Sales & Packing Register | Trace packed eggs | Propose | batch_ref, grade_code, carton_count, packed_date |
| C150 | From FL-108 · Vineyard Harvest & Winery Intake | Trace vineyard load | Propose | load_ref, block_ref, weight_qty, unit |
| C173 | From FL-122 · Scrap Metal Purchasing & Yard Inventory | Trace recovered material | Propose | receipt_ref, grade_ref, weight_qty, unit |
| C343 | From FL-071 · Bakery Wholesale Orders & Production Runs | Trace bakery batch | Propose | batch_ref, product_ref, quantity, unit |
| C358 | To FL-098 · Warehouse Picking & Bin Replenishment | Check lot balance | Lookup | lot_ref, product_ref, quantity, unit |
| C369 | From FL-110 · Shearing Shed Team & Bale Records | Trace wool bale | Propose | bale_ref, run_ref, weight_qty, unit |
| C378 | From FL-124 · Community Compost Drop-Off & Batch Tracking | Trace compost output | Propose | batch_ref, weight_qty, unit |

## FL-095 · Supplier Sample & Specification Approval

Manufacturing & supply · `fl-095-supplier-sample-spec-approval`

**Preserve this rule.** A new specification revision cannot inherit approval without review.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C137 | To FL-092 · Bill of Materials & Product Costing | Check approved specification | Lookup | component_ref, spec_ref, revision_ref, approved_at |

## FL-096 · Packaging Label Version Control

Manufacturing & supply · `fl-096-packaging-label-version-control`

**Preserve this rule.** Only the approved language and size combination appears in the print queue.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C138 | To FL-094 · Product Batch & Lot Traceability | Check effective label | Lookup | product_ref, label_ref, revision_ref, effective_date |

## FL-097 · Machine Maintenance & Spare Parts Planning

Manufacturing & supply · `fl-097-machine-maintenance-spares`

**Preserve this rule.** A lower meter reading requires a recorded reset or correction.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C002 | From FL-001 · Equipment Hire & Rental Management | Request repair after failed return check | Propose | asset_ref, fault_code, inspected_at |
| C019 | From FL-010 · Musical Instrument Rental & Repairs | Request instrument repair | Propose | instrument_ref, fault_code, due_at |
| C139 | To FL-098 · Warehouse Picking & Bin Replenishment | Request parts pick | Propose | order_ref, part_ref, quantity, unit |
| C146 | From FL-104 · Farm Machinery Contractor Scheduling | Schedule by machine reading | Propose | machine_ref, reading_qty, unit, logged_at |
| C291 | From FL-239 · Work Vehicle Pool Reservations | Update service reading | Propose | vehicle_ref, reading_qty, unit, recorded_at |
| C359 | To FL-120 · Industrial Shutdown Parts Kitting | Prepare shutdown maintenance | Propose | order_ref, machine_ref, due_date |
| C381 | From FL-130 · Appliance Reuse & Donation Workshop | Request donation repair | Propose | item_ref, fault_code |
| C404 | From FL-170 · School Resource Kit Checkout | Repair resource kit | Propose | kit_ref, component_ref, fault_code |

## FL-098 · Warehouse Picking & Bin Replenishment

Manufacturing & supply · `fl-098-warehouse-picking-replenishment`

**Preserve this rule.** A short pick reduces stock only by the quantity taken.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C075 | From FL-045 · Windscreen Replacement & Mobile Fitting | Pick van parts | Propose | job_ref, part_ref, quantity, route_ref, unit |
| C114 | From FL-076 · Market Stall Sales & Unsold Stock | Transfer market load | Propose | market_ref, product_ref, quantity, unit |
| C139 | From FL-097 · Machine Maintenance & Spare Parts Planning | Request parts pick | Propose | order_ref, part_ref, quantity, unit |
| C140 | To FL-249 · Supplier Catalogue & Reorder Comparison | Compare low-stock purchases | Propose | product_ref, shortage_qty, unit |
| C141 | From FL-099 · Wholesale Price Lists & Customer Order Portal | Pick accepted wholesale order | Propose | order_ref, product_ref, quantity, unit |
| C171 | From FL-120 · Industrial Shutdown Parts Kitting | Request kit picking | Propose | kit_ref, requirement_ref, part_ref, quantity, unit |
| C324 | From FL-037 · Reusable Pallet & Crate Exchange | Reconcile container transfer | Propose | container_ref, bin_ref, quantity, unit |
| C345 | From FL-073 · Coffee Roastery Batch & Wholesale Orders | Show packed coffee available | Lookup | lot_ref, product_ref, weight_qty, unit |
| C358 | From FL-094 · Product Batch & Lot Traceability | Check lot balance | Lookup | lot_ref, product_ref, quantity, unit |
| C360 | To FL-033 · Courier Dispatch & Proof of Delivery | Dispatch completed pick | Propose | order_ref, parcel_count, ready_at |
| C363 | From FL-101 · Plant Nursery Propagation & Bench Space | Show nursery stock | Lookup | batch_ref, variety_ref, quantity, unit |
| C364 | From FL-102 · Orchard Picking & Bin Traceability | Transfer harvest bins | Propose | bin_ref, block_ref, quantity, unit |

## FL-099 · Wholesale Price Lists & Customer Order Portal

Manufacturing & supply · `fl-099-wholesale-price-lists-portal`

**Preserve this rule.** A buyer cannot load another account’s negotiated price list.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C111 | From FL-073 · Coffee Roastery Batch & Wholesale Orders | Review wholesale fulfilment | Finance | order_ref, account_ref, product_ref, quantity, unit |
| C141 | To FL-098 · Warehouse Picking & Bin Replenishment | Pick accepted wholesale order | Propose | order_ref, product_ref, quantity, unit |
| C361 | To FL-242 · Online Quotes & Customer Option Selection | Review authorised tier price | Finance | product_ref, tier_ref, price_minor, currency |

## FL-100 · Factory Tooling & Calibration Register

Manufacturing & supply · `fl-100-factory-tooling-calibration`

**Preserve this rule.** Placing a gauge on hold prevents further issues while retaining existing usage records.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C053 | From FL-029 · Survey Field Records & Deliverable Tracking | Request survey gauge check | Propose | instrument_ref, check_due_date |
| C142 | To FL-091 · Small Factory Work Orders & Production Routing | Show gauge hold | Lookup | gauge_ref, hold_status, effective_at |
| C362 | To FL-243 · Business Asset Register & QR Labels | Show calibration status | Lookup | gauge_ref, checked_at, status |

## FL-101 · Plant Nursery Propagation & Bench Space

Agriculture & horticulture · `fl-101-plant-nursery-propagation`

**Preserve this rule.** Losing 12 of 100 seedlings reduces the available batch to 88.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C143 | To FL-129 · Habitat Restoration Project Monitoring | Plan nursery planting | Propose | batch_ref, species_ref, quantity, unit |
| C180 | From FL-129 · Habitat Restoration Project Monitoring | Forecast species need | Lookup | species_ref, quantity, planting_date, unit |
| C363 | To FL-098 · Warehouse Picking & Bin Replenishment | Show nursery stock | Lookup | batch_ref, variety_ref, quantity, unit |

## FL-102 · Orchard Picking & Bin Traceability

Agriculture & horticulture · `fl-102-orchard-picking-bin-traceability`

**Preserve this rule.** A duplicate bin receipt cannot double the harvested tonnage.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C144 | To FL-094 · Product Batch & Lot Traceability | Trace graded fruit | Propose | bin_ref, block_ref, harvest_date, weight_qty, unit |
| C364 | To FL-098 · Warehouse Picking & Bin Replenishment | Transfer harvest bins | Propose | bin_ref, block_ref, quantity, unit |

## FL-103 · Livestock Agistment & Paddock Billing

Agriculture & horticulture · `fl-103-livestock-agistment-billing`

**Preserve this rule.** Moving a group between paddocks cannot bill the transfer day twice.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C145 | To FL-136 · Equestrian Stable Boarding & Extras | Review horse arrival only | Restricted | animal_ref, origin_ref, destination_ref, move_date |
| C365 | To FL-250 · Small Business Job Profitability Review | Reconcile boarding revenue | Finance | job_ref, period_ref, revenue_minor, currency |

## FL-104 · Farm Machinery Contractor Scheduling

Agriculture & horticulture · `fl-104-farm-machinery-scheduling`

**Preserve this rule.** A weather delay records elapsed time separately from hectares worked.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C146 | To FL-097 · Machine Maintenance & Spare Parts Planning | Schedule by machine reading | Propose | machine_ref, reading_qty, unit, logged_at |
| C366 | To FL-231 · Staff Rostering & Shift Swaps | Staff machine booking | Propose | machine_ref, role_ref, start_at, end_at |
| C368 | From FL-109 · Irrigation Equipment & Water Usage Log | Avoid irrigation conflict | Propose | field_ref, start_at, end_at |

## FL-105 · Beekeeping Apiary & Honey Extraction Records

Agriculture & horticulture · `fl-105-beekeeping-apiary-honey`

**Preserve this rule.** Moving a hive preserves the site attached to its earlier harvest.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C147 | To FL-094 · Product Batch & Lot Traceability | Trace honey batch | Propose | batch_ref, harvest_ref, weight_qty, unit |

## FL-106 · Cut Flower Farm Harvest & Florist Orders

Agriculture & horticulture · `fl-106-cut-flower-farm-orders`

**Preserve this rule.** A shortage of ten stems cannot disappear through rounding into bunches.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C148 | To FL-083 · Florist Orders & Timed Deliveries | Confirm flower allocation | Propose | order_ref, variety_ref, stems_count, ready_at |
| C351 | From FL-083 · Florist Orders & Timed Deliveries | Request stems | Propose | variety_ref, stems_count, due_date |

## FL-107 · Farm Gate Egg Sales & Packing Register

Agriculture & horticulture · `fl-107-farm-gate-egg-sales`

**Preserve this rule.** Twenty-five eggs packed by the dozen leave one loose egg.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C149 | To FL-094 · Product Batch & Lot Traceability | Trace packed eggs | Propose | batch_ref, grade_code, carton_count, packed_date |
| C367 | To FL-077 · Community Supported Agriculture Box Orders | Plan egg allocation | Propose | product_ref, carton_count, delivery_date |

## FL-108 · Vineyard Harvest & Winery Intake

Agriculture & horticulture · `fl-108-vineyard-harvest-winery`

**Preserve this rule.** A load with tare above gross is flagged before posting.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C150 | To FL-094 · Product Batch & Lot Traceability | Trace vineyard load | Propose | load_ref, block_ref, weight_qty, unit |

## FL-109 · Irrigation Equipment & Water Usage Log

Agriculture & horticulture · `fl-109-irrigation-water-usage`

**Preserve this rule.** Replacing a meter starts a new baseline without a negative usage spike.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C151 | To FL-128 · Commercial Utility Meter Reconciliation | Identify water meter | Lookup | meter_ref, zone_ref, unit |
| C179 | From FL-128 · Commercial Utility Meter Reconciliation | Review water meter reading | Propose | meter_ref, reading_qty, unit, read_at |
| C368 | To FL-104 · Farm Machinery Contractor Scheduling | Avoid irrigation conflict | Propose | field_ref, start_at, end_at |

## FL-110 · Shearing Shed Team & Bale Records

Agriculture & horticulture · `fl-110-shearing-shed-bales`

**Preserve this rule.** Closing a partly filled bale on the next shift creates one dispatch entry.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C152 | To FL-035 · Freight Consolidation & Pallet Allocation | Consolidate wool dispatch | Propose | dispatch_ref, bale_count, weight_qty, unit |
| C369 | To FL-094 · Product Batch & Lot Traceability | Trace wool bale | Propose | bale_ref, run_ref, weight_qty, unit |

## FL-111 · Mine Shift Handover & Outstanding Actions

Mining, quarrying & heavy industry · `fl-111-mine-shift-handover`

**Preserve this rule.** An unresolved action survives a shift change with its original owner history.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C153 | From FL-243 · Business Asset Register & QR Labels | Identify shift plant | Lookup | asset_ref, plant_code, site_ref, location_ref |
| C156 | To FL-113 · Mining Equipment Component Rebuilds | Request component assessment | Propose | action_ref, asset_ref, origin_shift_ref, component_ref, fault_code |
| C157 | From FL-113 · Mining Equipment Component Rebuilds | Review completion against original action | Propose | request_ref, action_ref, rebuild_ref, completion_at |
| C158 | From FL-117 · Heavy Equipment Standby & Delay Analysis | Show recorded downtime | Lookup | asset_ref, shift_ref, start_at, end_at, reason_code |
| C159 | To FL-116 · Haul Road Maintenance Requests | Propose road repair | Propose | action_ref, section_ref, priority_code, origin_shift_ref |
| C160 | From FL-116 · Haul Road Maintenance Requests | Show inspection outcome | Lookup | section_ref, inspection_ref, status, inspected_at |
| C370 | To FL-118 · Remote Work Camp Rooms & Crew Swings | Show crew swing windows | Lookup | site_ref, shift_ref, start_at, end_at |

## FL-112 · Quarry Weighbridge & Customer Dockets

Mining, quarrying & heavy industry · `fl-112-quarry-weighbridge-dockets`

**Preserve this rule.** Voiding a ten-tonne docket restores ten tonnes to the order balance.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C161 | To FL-115 · Ore Stockpile Movement Reconciliation | Review outbound stock movement | Propose | docket_ref, product_ref, pile_ref, mass_qty, unit, issued_at |
| C162 | To FL-115 · Ore Stockpile Movement Reconciliation | Reverse original approved movement | Propose | reversal_ref, docket_ref, movement_ref, mass_qty, unit, reversed_at |
| C163 | To FL-119 · Contract Mining Quantity Claims | Stage eligible measured quantity | Finance | docket_ref, contract_ref, rate_item_ref, mass_qty, unit |

## FL-113 · Mining Equipment Component Rebuilds

Mining, quarrying & heavy industry · `fl-113-mining-component-rebuilds`

**Preserve this rule.** A component cannot be fitted to two machines at the same time.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C154 | From FL-243 · Business Asset Register & QR Labels | Identify rebuild machine | Lookup | asset_ref, plant_code, site_ref, model_code |
| C156 | From FL-111 · Mine Shift Handover & Outstanding Actions | Request component assessment | Propose | action_ref, asset_ref, origin_shift_ref, component_ref, fault_code |
| C157 | To FL-111 · Mine Shift Handover & Outstanding Actions | Review completion against original action | Propose | request_ref, action_ref, rebuild_ref, completion_at |
| C164 | To FL-120 · Industrial Shutdown Parts Kitting | Kit rebuild parts | Propose | rebuild_ref, job_ref, part_ref, quantity, unit |
| C371 | To FL-117 · Heavy Equipment Standby & Delay Analysis | Show fitted component | Lookup | asset_ref, component_ref, installed_at |

## FL-114 · Drill Core Tray & Sample Register

Mining, quarrying & heavy industry · `fl-114-drill-core-sample-register`

**Preserve this rule.** An overlapping interval raises a visible exception before dispatch.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C165 | To FL-125 · Environmental Sample Collection & Custody | Record sealed sample transfer | Restricted | dispatch_ref, sample_ref, container_ref, sealed_at |
| C372 | To FL-243 · Business Asset Register & QR Labels | Register tray location | Propose | tray_ref, rack_ref |

## FL-115 · Ore Stockpile Movement Reconciliation

Mining, quarrying & heavy industry · `fl-115-ore-stockpile-reconciliation`

**Preserve this rule.** A 50-tonne transfer reduces one pile and increases the other by 50.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C161 | From FL-112 · Quarry Weighbridge & Customer Dockets | Review outbound stock movement | Propose | docket_ref, product_ref, pile_ref, mass_qty, unit, issued_at |
| C162 | From FL-112 · Quarry Weighbridge & Customer Dockets | Reverse original approved movement | Propose | reversal_ref, docket_ref, movement_ref, mass_qty, unit, reversed_at |
| C166 | To FL-119 · Contract Mining Quantity Claims | Compare surveyed quantities | Finance | survey_ref, pile_ref, period_ref, mass_qty, unit |

## FL-116 · Haul Road Maintenance Requests

Mining, quarrying & heavy industry · `fl-116-haul-road-maintenance`

**Preserve this rule.** Completing one section leaves unrelated reports on the same road open.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C159 | From FL-111 · Mine Shift Handover & Outstanding Actions | Propose road repair | Propose | action_ref, section_ref, priority_code, origin_shift_ref |
| C160 | To FL-111 · Mine Shift Handover & Outstanding Actions | Show inspection outcome | Lookup | section_ref, inspection_ref, status, inspected_at |
| C167 | To FL-117 · Heavy Equipment Standby & Delay Analysis | Show roadwork overlap only | Lookup | section_ref, work_order_ref, start_at, end_at |
| C373 | To FL-120 · Industrial Shutdown Parts Kitting | Prepare roadwork kit | Propose | work_order_ref, section_ref, due_date |

## FL-117 · Heavy Equipment Standby & Delay Analysis

Mining, quarrying & heavy industry · `fl-117-heavy-equipment-standby`

**Preserve this rule.** Two overlapping 30-minute stops offset by ten minutes total 40 minutes.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C155 | From FL-243 · Business Asset Register & QR Labels | Identify downtime asset | Lookup | asset_ref, plant_code, site_ref |
| C158 | To FL-111 · Mine Shift Handover & Outstanding Actions | Show recorded downtime | Lookup | asset_ref, shift_ref, start_at, end_at, reason_code |
| C167 | From FL-116 · Haul Road Maintenance Requests | Show roadwork overlap only | Lookup | section_ref, work_order_ref, start_at, end_at |
| C168 | To FL-119 · Contract Mining Quantity Claims | Review eligible standby time | Finance | event_ref, contract_ref, duration_min, approved_at |
| C371 | From FL-113 · Mining Equipment Component Rebuilds | Show fitted component | Lookup | asset_ref, component_ref, installed_at |

## FL-118 · Remote Work Camp Rooms & Crew Swings

Mining, quarrying & heavy industry · `fl-118-remote-work-camp-rooms`

**Preserve this rule.** An extended stay flags an incoming overlap before reassignment.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C169 | From FL-231 · Staff Rostering & Shift Swaps | Reserve crew accommodation | Restricted | worker_ref, swing_ref, start_at, end_at |
| C370 | From FL-111 · Mine Shift Handover & Outstanding Actions | Show crew swing windows | Lookup | site_ref, shift_ref, start_at, end_at |
| C374 | To FL-231 · Staff Rostering & Shift Swaps | Roster room turnaround | Propose | room_ref, start_at, duration_min |

## FL-119 · Contract Mining Quantity Claims

Mining, quarrying & heavy industry · `fl-119-contract-mining-claims`

**Preserve this rule.** A disputed quantity stays out of the approved subtotal until resolved.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C163 | From FL-112 · Quarry Weighbridge & Customer Dockets | Stage eligible measured quantity | Finance | docket_ref, contract_ref, rate_item_ref, mass_qty, unit |
| C166 | From FL-115 · Ore Stockpile Movement Reconciliation | Compare surveyed quantities | Finance | survey_ref, pile_ref, period_ref, mass_qty, unit |
| C168 | From FL-117 · Heavy Equipment Standby & Delay Analysis | Review eligible standby time | Finance | event_ref, contract_ref, duration_min, approved_at |
| C170 | To FL-250 · Small Business Job Profitability Review | Reconcile approved contract value | Finance | job_ref, claim_ref, approved_minor, currency |

## FL-120 · Industrial Shutdown Parts Kitting

Mining, quarrying & heavy industry · `fl-120-industrial-shutdown-kitting`

**Preserve this rule.** A kit missing one mandatory component cannot be marked complete.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C164 | From FL-113 · Mining Equipment Component Rebuilds | Kit rebuild parts | Propose | rebuild_ref, job_ref, part_ref, quantity, unit |
| C171 | To FL-098 · Warehouse Picking & Bin Replenishment | Request kit picking | Propose | kit_ref, requirement_ref, part_ref, quantity, unit |
| C359 | From FL-097 · Machine Maintenance & Spare Parts Planning | Prepare shutdown maintenance | Propose | order_ref, machine_ref, due_date |
| C373 | From FL-116 · Haul Road Maintenance Requests | Prepare roadwork kit | Propose | work_order_ref, section_ref, due_date |
| C375 | To FL-249 · Supplier Catalogue & Reorder Comparison | Source kit shortages | Propose | part_ref, quantity, unit |

## FL-121 · Commercial Waste Collection Exceptions

Waste, utilities & environment · `fl-121-commercial-waste-exceptions`

**Preserve this rule.** A missed collection remains uncompleted after a reattempt is scheduled.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C012 | From FL-006 · Portable Toilet Hire & Servicing | Schedule contracted waste stop | Propose | site_ref, unit_ref, service_date, service_code |
| C056 | From FL-032 · Skip Bin Hire & Collection Scheduling | Schedule bin collection | Propose | bin_ref, site_ref, window_at |
| C172 | To FL-220 · Shared Inbox Assignment & Response Review | Triage missed service | Propose | stop_ref, exception_code, due_at |

## FL-122 · Scrap Metal Purchasing & Yard Inventory

Waste, utilities & environment · `fl-122-scrap-metal-purchasing`

**Preserve this rule.** A later price update does not alter an issued purchase statement.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C173 | To FL-094 · Product Batch & Lot Traceability | Trace recovered material | Propose | receipt_ref, grade_ref, weight_qty, unit |
| C376 | To FL-250 · Small Business Job Profitability Review | Attribute scrap revenue | Finance | job_ref, sale_ref, revenue_minor, currency |

## FL-123 · Reusable Building Materials Salvage

Waste, utilities & environment · `fl-123-reusable-building-salvage`

**Preserve this rule.** A unique reclaimed door cannot be promised to two buyers.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C174 | To FL-228 · Interior Design Furniture & Finish Procurement | Find reusable furniture | Lookup | item_ref, dimensions_code, condition_code, available_flag |
| C377 | To FL-033 · Courier Dispatch & Proof of Delivery | Collect released salvage | Propose | item_ref, collection_ref, window_at |

## FL-124 · Community Compost Drop-Off & Batch Tracking

Waste, utilities & environment · `fl-124-community-compost-tracking`

**Preserve this rule.** Moving material between batches never increases total member contributions.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C175 | To FL-186 · Community Garden Plot Allocation | Allocate compost | Propose | plot_ref, batch_ref, quantity, unit |
| C378 | To FL-094 · Product Batch & Lot Traceability | Trace compost output | Propose | batch_ref, weight_qty, unit |

## FL-125 · Environmental Sample Collection & Custody

Waste, utilities & environment · `fl-125-environmental-sample-custody`

**Preserve this rule.** A missing container remains flagged when the rest of a shipment arrives.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C165 | From FL-114 · Drill Core Tray & Sample Register | Record sealed sample transfer | Restricted | dispatch_ref, sample_ref, container_ref, sealed_at |
| C176 | To FL-129 · Habitat Restoration Project Monitoring | Show receipt without lab results | Restricted | plot_ref, sample_ref, receipt_ref, received_at |

## FL-126 · Tree Inventory & Arborist Work Requests

Waste, utilities & environment · `fl-126-tree-inventory-arborist`

**Preserve this rule.** Retiring a tree marker preserves all prior observations.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C177 | To FL-052 · Strata Requests & Committee Decisions | Request common tree work | Propose | site_ref, tree_ref, request_ref, priority_code |
| C379 | To FL-231 · Staff Rostering & Shift Swaps | Schedule tree crew | Propose | site_ref, role_ref, start_at, end_at |

## FL-127 · Solar Installation Enquiries & Proposal Tracking

Waste, utilities & environment · `fl-127-solar-installation-enquiries`

**Preserve this rule.** A revised equipment option cannot reuse an earlier approval.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C035 | From FL-019 · Solar Panel Cleaning & Site Portfolio | Show last array clean | Lookup | site_ref, array_ref, service_date |
| C178 | To FL-013 · Electrical Contractor Job & Circuit Records | Stage electrical site setup | Propose | site_ref, proposal_ref, array_ref, approved_at |
| C380 | To FL-242 · Online Quotes & Customer Option Selection | Prepare solar options | Finance | proposal_ref, amount_minor, currency |

## FL-128 · Commercial Utility Meter Reconciliation

Waste, utilities & environment · `fl-128-commercial-utility-meters`

**Preserve this rule.** Missing submeter data is shown as unknown instead of zero.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C151 | From FL-109 · Irrigation Equipment & Water Usage Log | Identify water meter | Lookup | meter_ref, zone_ref, unit |
| C179 | To FL-109 · Irrigation Equipment & Water Usage Log | Review water meter reading | Propose | meter_ref, reading_qty, unit, read_at |

## FL-129 · Habitat Restoration Project Monitoring

Waste, utilities & environment · `fl-129-habitat-restoration-monitoring`

**Preserve this rule.** Replacement seedlings cannot inflate the original cohort’s survival percentage.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C143 | From FL-101 · Plant Nursery Propagation & Bench Space | Plan nursery planting | Propose | batch_ref, species_ref, quantity, unit |
| C176 | From FL-125 · Environmental Sample Collection & Custody | Show receipt without lab results | Restricted | plot_ref, sample_ref, receipt_ref, received_at |
| C180 | To FL-101 · Plant Nursery Propagation & Bench Space | Forecast species need | Lookup | species_ref, quantity, planting_date, unit |

## FL-130 · Appliance Reuse & Donation Workshop

Waste, utilities & environment · `fl-130-appliance-reuse-donation`

**Preserve this rule.** An item assigned to parts recovery cannot also be allocated for donation.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C181 | To FL-187 · Charity Donation Sorting & Distribution | Reserve cleared donation | Restricted | item_ref, placement_ref, cleared_at |
| C381 | To FL-097 · Machine Maintenance & Spare Parts Planning | Request donation repair | Propose | item_ref, fault_code |

## FL-131 · Pet Boarding Kennel & Cattery Reservations

Animal care & equestrian services · `fl-131-pet-boarding-kennel`

**Preserve this rule.** A household-sharing enclosure cannot accept an unrelated pet on overlapping dates.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C182 | To FL-132 · Pet Grooming Styles & Repeat Bookings | Request grooming during stay | Propose | pet_ref, stay_ref, service_code, window_at |
| C188 | From FL-137 · Pet Transport & Handover Tracking | Review boarding arrival | Restricted | pet_ref, journey_ref, handover_at |
| C382 | To FL-231 · Staff Rostering & Shift Swaps | Staff enclosure turnover | Propose | enclosure_ref, start_at, duration_min |

## FL-132 · Pet Grooming Styles & Repeat Bookings

Animal care & equestrian services · `fl-132-pet-grooming-styles`

**Preserve this rule.** Booking a shared bath cannot overlap another dog’s reserved bath time.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C182 | From FL-131 · Pet Boarding Kennel & Cattery Reservations | Request grooming during stay | Propose | pet_ref, stay_ref, service_code, window_at |
| C183 | To FL-245 · Business Appointment Cancellation Waitlist | Offer vacated grooming slot | Restricted | resource_ref, start_at, duration_min |
| C297 | From FL-245 · Business Appointment Cancellation Waitlist | Request slot revalidation | Restricted | slot_ref, booking_ref, start_at |

## FL-133 · Horse Riding School Lesson Allocation

Animal care & equestrian services · `fl-133-horse-riding-lessons`

**Preserve this rule.** An unavailable horse is excluded from every simultaneous lesson.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C184 | To FL-136 · Equestrian Stable Boarding & Extras | Show lesson commitments | Lookup | horse_ref, lesson_ref, start_at, end_at |
| C187 | From FL-136 · Equestrian Stable Boarding & Extras | Show stable location | Lookup | horse_ref, stable_ref, effective_at |

## FL-134 · Animal Rescue Foster & Adoption Placements

Animal care & equestrian services · `fl-134-animal-rescue-foster`

**Preserve this rule.** A public profile never displays a foster carer’s residential address.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C185 | To FL-137 · Pet Transport & Handover Tracking | Arrange approved transfer | Restricted | animal_ref, transfer_ref, pickup_at, destination_ref |

## FL-135 · Mobile Dog Wash Route Scheduling

Animal care & equestrian services · `fl-135-mobile-dog-wash-routes`

**Preserve this rule.** Two dogs at one address create two service lines and one travel stop.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C186 | To FL-245 · Business Appointment Cancellation Waitlist | Offer spare route window | Lookup | route_ref, window_at, duration_min |
| C383 | To FL-239 · Work Vehicle Pool Reservations | Reserve wash van | Propose | route_ref, start_at, end_at |

## FL-136 · Equestrian Stable Boarding & Extras

Animal care & equestrian services · `fl-136-equestrian-stable-boarding`

**Preserve this rule.** A service included in the board package never incurs an extra fee.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C145 | From FL-103 · Livestock Agistment & Paddock Billing | Review horse arrival only | Restricted | animal_ref, origin_ref, destination_ref, move_date |
| C184 | From FL-133 · Horse Riding School Lesson Allocation | Show lesson commitments | Lookup | horse_ref, lesson_ref, start_at, end_at |
| C187 | To FL-133 · Horse Riding School Lesson Allocation | Show stable location | Lookup | horse_ref, stable_ref, effective_at |

## FL-137 · Pet Transport & Handover Tracking

Animal care & equestrian services · `fl-137-pet-transport-handover`

**Preserve this rule.** A second leg cannot record departure before the transfer is acknowledged.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C185 | From FL-134 · Animal Rescue Foster & Adoption Placements | Arrange approved transfer | Restricted | animal_ref, transfer_ref, pickup_at, destination_ref |
| C188 | To FL-131 · Pet Boarding Kennel & Cattery Reservations | Review boarding arrival | Restricted | pet_ref, journey_ref, handover_at |
| C191 | From FL-140 · Livestock Show Entries & Judging | Plan show transport | Restricted | animal_ref, event_ref, arrival_at |

## FL-138 · Dog Training Class Progress & Homework

Animal care & equestrian services · `fl-138-dog-training-progress`

**Preserve this rule.** One household cannot view another household’s practice notes.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C189 | To FL-188 · Community Hall Recurring User Administration | Request training venue | Propose | cohort_ref, space_ref, start_at, end_at |
| C384 | To FL-245 · Business Appointment Cancellation Waitlist | Offer vacated training place | Restricted | service_code, start_at, duration_min |

## FL-139 · Aquarium Maintenance & Tank Records

Animal care & equestrian services · `fl-139-aquarium-maintenance-tanks`

**Preserve this rule.** Two tanks at one address maintain independent measurement histories.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C190 | To FL-249 · Supplier Catalogue & Reorder Comparison | Source tank spares | Propose | tank_ref, part_ref, quantity, unit |
| C385 | To FL-246 · Recurring Service Contract Renewals | Prepare service renewal | Propose | tank_ref, service_date, next_date |

## FL-140 · Livestock Show Entries & Judging

Animal care & equestrian services · `fl-140-livestock-show-judging`

**Preserve this rule.** The same animal cannot receive two placings in one class.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C191 | To FL-137 · Pet Transport & Handover Tracking | Plan show transport | Restricted | animal_ref, event_ref, arrival_at |

## FL-141 · Allied Health Referral & Waitlist Management

Health & support service administration · `fl-141-allied-health-waitlist`

**Preserve this rule.** Declining Tuesday does not remove a person from the entire waiting list.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C192 | To FL-245 · Business Appointment Cancellation Waitlist | Offer vacated appointment | Restricted | slot_ref, resource_ref, start_at, duration_min |

## FL-142 · Mobility Equipment Loan & Return Service

Health & support service administration · `fl-142-mobility-equipment-loans`

**Preserve this rule.** A returned device awaiting staff review stays unavailable.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C193 | To FL-148 · Community Equipment Delivery & Installation | Arrange equipment delivery | Restricted | loan_ref, device_ref, accessory_count, due_at |
| C199 | From FL-148 · Community Equipment Delivery & Installation | Verify equipment delivery | Restricted | loan_ref, visit_ref, status, signed_at |
| C386 | To FL-243 · Business Asset Register & QR Labels | Show equipment inventory | Lookup | device_ref, model_code, serial_no |

## FL-143 · Dental Laboratory Case & Courier Tracking

Health & support service administration · `fl-143-dental-lab-case-tracking`

**Preserve this rule.** A remake links back to the original case without replacing its completion record.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C194 | To FL-033 · Courier Dispatch & Proof of Delivery | Route sealed lab parcel | Restricted | dispatch_ref, clinic_ref, parcel_count, ready_at |

## FL-144 · Community Transport Passenger Bookings

Health & support service administration · `fl-144-community-transport-bookings`

**Preserve this rule.** A companion uses a seat even when travelling under the same request.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C195 | To FL-239 · Work Vehicle Pool Reservations | Request accessible fleet slot | Restricted | trip_ref, vehicle_type, start_at, end_at |
| C196 | From FL-145 · Home Support Visit & Service Hours | Request visit transport | Restricted | visit_ref, pickup_zone_ref, arrival_at, vehicle_type |
| C387 | To FL-231 · Staff Rostering & Shift Swaps | Roster driver shift | Restricted | trip_ref, role_ref, start_at, end_at |

## FL-145 · Home Support Visit & Service Hours

Health & support service administration · `fl-145-home-support-visits`

**Preserve this rule.** A cancelled visit remains visible but adds no delivered hours.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C196 | To FL-144 · Community Transport Passenger Bookings | Request visit transport | Restricted | visit_ref, pickup_zone_ref, arrival_at, vehicle_type |
| C388 | To FL-234 · Timesheet Approval & Project Cost Allocation | Draft approved visit time | Restricted | worker_ref, job_ref, duration_min |

## FL-146 · Interpreter Bookings for Health Services

Health & support service administration · `fl-146-interpreter-health-bookings`

**Preserve this rule.** A remote assignment cannot overlap an on-site session for the same interpreter.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C197 | To FL-149 · Practice Room & Shared Equipment Bookings | Request interpreter room | Restricted | booking_ref, room_ref, start_at, duration_min |
| C389 | To FL-234 · Timesheet Approval & Project Cost Allocation | Draft interpreter time | Restricted | worker_ref, job_ref, duration_min |

## FL-147 · Optical Frame Orders & Collection Tracking

Health & support service administration · `fl-147-optical-frame-orders`

**Preserve this rule.** A customer ordering two pairs can collect one while the other remains pending.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C198 | To FL-244 · Customer Order Pickup & Collection Queue | Stage optical collection | Restricted | shipment_ref, order_ref, ready_at |
| C390 | To FL-249 · Supplier Catalogue & Reorder Comparison | Reorder frame stock | Propose | frame_ref, quantity, unit |

## FL-148 · Community Equipment Delivery & Installation

Health & support service administration · `fl-148-community-equipment-delivery`

**Preserve this rule.** A missing mandatory fitting leaves the installation open after delivery.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C193 | From FL-142 · Mobility Equipment Loan & Return Service | Arrange equipment delivery | Restricted | loan_ref, device_ref, accessory_count, due_at |
| C199 | To FL-142 · Mobility Equipment Loan & Return Service | Verify equipment delivery | Restricted | loan_ref, visit_ref, status, signed_at |

## FL-149 · Practice Room & Shared Equipment Bookings

Health & support service administration · `fl-149-practice-room-bookings`

**Preserve this rule.** Two rooms cannot reserve the same portable device simultaneously.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C197 | From FL-146 · Interpreter Bookings for Health Services | Request interpreter room | Restricted | booking_ref, room_ref, start_at, duration_min |
| C200 | To FL-219 · Meeting Room AV Support & Equipment Checks | Prepare room equipment | Restricted | room_ref, start_at, end_at, equipment_ref |
| C278 | From FL-226 · Independent Research Interview Management | Reserve anonymous interview slot | Restricted | session_token, room_ref, start_at, end_at |
| C391 | To FL-245 · Business Appointment Cancellation Waitlist | Offer released room | Restricted | room_ref, start_at, duration_min |

## FL-150 · Medical Records Request Administration

Health & support service administration · `fl-150-medical-records-requests`

**Preserve this rule.** A receptionist cannot mark a request released without the required reviewer decision.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C201 | To FL-241 · Client Management & Document Portal | Request administrative follow-up only | Restricted | case_token, due_date |

## FL-151 · Barber Walk-In Queue & Chair Management

Beauty, fashion & personal care · `fl-151-barber-walk-in-queue`

**Preserve this rule.** A ticket requesting a particular barber stays queued when a different chair opens.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C202 | To FL-158 · Beauty Chair & Treatment Room Rentals | View chair occupancy | Lookup | chair_ref, start_at, end_at |
| C209 | From FL-158 · Beauty Chair & Treatment Room Rentals | View available chair blocks | Lookup | chair_ref, start_at, end_at, availability_code |
| C392 | To FL-245 · Business Appointment Cancellation Waitlist | Offer barber cancellation | Restricted | chair_ref, start_at, duration_min |

## FL-152 · Nail Art Design Quotes & Appointment Timing

Beauty, fashion & personal care · `fl-152-nail-art-design-quotes`

**Preserve this rule.** Adding two feature nails changes the price and duration for two nails only.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C203 | To FL-158 · Beauty Chair & Treatment Room Rentals | Reserve nail station | Propose | station_ref, start_at, duration_min |
| C393 | To FL-242 · Online Quotes & Customer Option Selection | Prepare art option | Finance | estimate_ref, amount_minor, currency |

## FL-153 · Mobile Wedding Hair & Makeup Scheduling

Beauty, fashion & personal care · `fl-153-mobile-wedding-beauty`

**Preserve this rule.** The schedule highlights any assignment finishing after the departure deadline.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C204 | To FL-231 · Staff Rostering & Shift Swaps | Roster wedding team | Propose | event_ref, role_ref, start_at, end_at |

## FL-154 · Tattoo Enquiries & Design Deposits

Beauty, fashion & personal care · `fl-154-tattoo-enquiries-deposits`

**Preserve this rule.** Moving an appointment preserves its deposit without duplicating the credit.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C205 | To FL-245 · Business Appointment Cancellation Waitlist | Offer cancelled session | Restricted | resource_ref, start_at, duration_min |
| C394 | To FL-250 · Small Business Job Profitability Review | Reconcile applied credit | Finance | job_ref, credit_minor, currency |

## FL-155 · Wig & Hairpiece Custom Orders

Beauty, fashion & personal care · `fl-155-wig-hairpiece-orders`

**Preserve this rule.** Updating a repeat order leaves the earlier specification unchanged.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C206 | To FL-245 · Business Appointment Cancellation Waitlist | Offer fitting opening | Restricted | service_code, start_at, duration_min |
| C395 | To FL-244 · Customer Order Pickup & Collection Queue | Stage private pickup | Restricted | order_ref, ready_at |

## FL-156 · Personal Styling & Wardrobe Planning

Beauty, fashion & personal care · `fl-156-personal-styling-wardrobe`

**Preserve this rule.** A jacket used in three outfits is counted once in the wardrobe.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C207 | To FL-159 · Fashion Sample Loans & Press Returns | Request styling sample | Propose | look_ref, sample_ref, due_date |
| C210 | From FL-159 · Fashion Sample Loans & Press Returns | Show sample due date | Lookup | sample_ref, loan_ref, due_date |

## FL-157 · Spa Treatment Packages & Gift Vouchers

Beauty, fashion & personal care · `fl-157-spa-packages-vouchers`

**Preserve this rule.** Redeeming the same appointment twice cannot consume two entitlements.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C208 | To FL-245 · Business Appointment Cancellation Waitlist | Show cancelled package slot | Lookup | service_code, start_at, duration_min |
| C396 | To FL-250 · Small Business Job Profitability Review | Reconcile redeemed value | Finance | job_ref, redemption_ref, amount_minor, currency |

## FL-158 · Beauty Chair & Treatment Room Rentals

Beauty, fashion & personal care · `fl-158-beauty-chair-rentals`

**Preserve this rule.** A room released for one week remains booked for the rest of the series.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C202 | From FL-151 · Barber Walk-In Queue & Chair Management | View chair occupancy | Lookup | chair_ref, start_at, end_at |
| C203 | From FL-152 · Nail Art Design Quotes & Appointment Timing | Reserve nail station | Propose | station_ref, start_at, duration_min |
| C209 | To FL-151 · Barber Walk-In Queue & Chair Management | View available chair blocks | Lookup | chair_ref, start_at, end_at, availability_code |

## FL-159 · Fashion Sample Loans & Press Returns

Beauty, fashion & personal care · `fl-159-fashion-sample-loans`

**Preserve this rule.** A partially returned look keeps its missing accessories outstanding.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C207 | From FL-156 · Personal Styling & Wardrobe Planning | Request styling sample | Propose | look_ref, sample_ref, due_date |
| C210 | To FL-156 · Personal Styling & Wardrobe Planning | Show sample due date | Lookup | sample_ref, loan_ref, due_date |
| C397 | To FL-082 · Laundry & Dry Cleaning Order Tracking | Request sample cleaning | Propose | sample_ref, service_code, due_date |

## FL-160 · Made-to-Measure Suit Orders

Beauty, fashion & personal care · `fl-160-made-to-measure-suits`

**Preserve this rule.** Adjusting sleeve length for one wearer does not affect the wedding party’s other suits.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C211 | To FL-081 · Clothing Alterations & Fitting Orders | Request suit alterations | Restricted | commission_ref, garment_ref, alteration_code, due_at |
| C398 | To FL-249 · Supplier Catalogue & Reorder Comparison | Source selected fabric | Propose | fabric_ref, length_qty, unit |

## FL-161 · Dance School Enrolments & Costumes

Education & training · `fl-161-dance-school-costumes`

**Preserve this rule.** A student performing twice in one costume needs only one garment order.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C009 | To FL-004 · Costume Hire & Fitting Reservations | Request costume sizes | Restricted | costume_ref, size_code, quantity, due_at, unit |
| C212 | To FL-188 · Community Hall Recurring User Administration | Request rehearsal space | Restricted | class_ref, space_ref, start_at, end_at |

## FL-162 · Driving Instructor Lesson Packages

Education & training · `fl-162-driving-lesson-packages`

**Preserve this rule.** A 90-minute lesson deducts exactly 90 minutes from a five-hour package.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C213 | To FL-239 · Work Vehicle Pool Reservations | Request lesson vehicle | Restricted | lesson_ref, vehicle_type, start_at, end_at |
| C399 | To FL-245 · Business Appointment Cancellation Waitlist | Offer cancelled lesson | Restricted | service_code, start_at, duration_min |

## FL-163 · Music Teacher Practice & Recital Planner

Education & training · `fl-163-music-recital-planner`

**Preserve this rule.** A duet appears once in the running time while crediting both students.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C214 | To FL-194 · Stage Crew Calls & Production Cues | Stage recital call | Restricted | recital_ref, slot_ref, stage_ref, start_at |
| C400 | To FL-010 · Musical Instrument Rental & Repairs | Request recital instrument stock | Restricted | instrument_type, quantity, start_at, end_at, unit |

## FL-164 · Workplace Training Competency Matrix

Education & training · `fl-164-workplace-competency-matrix`

**Preserve this rule.** Attendance alone never changes an assessment to competent.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C215 | To FL-231 · Staff Rostering & Shift Swaps | Check reviewed competency | Restricted | worker_ref, role_ref, eligibility_code, valid_until |
| C218 | From FL-167 · Apprenticeship Work Log & Supervisor Sign-Off | Review approved learning evidence | Restricted | apprentice_ref, category_ref, decision_ref, verified_at |
| C220 | From FL-169 · Short Course Waitlists & Attendance Certificates | Review course completion | Restricted | worker_ref, skill_ref, certificate_ref, issued_at |
| C401 | To FL-169 · Short Course Waitlists & Attendance Certificates | Show training demand | Lookup | skill_ref, role_ref |
| C442 | From FL-232 · Casual Labour Requests & Agency Placements | Show role requirements | Lookup | role_ref, skill_ref |

## FL-165 · School Excursion Permission & Bus Lists

Education & training · `fl-165-school-excursion-bus`

**Preserve this rule.** A withdrawn permission immediately flags an existing bus allocation.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C216 | To FL-239 · Work Vehicle Pool Reservations | Request bus capacity only | Restricted | trip_ref, seat_count, start_at, end_at |

## FL-166 · Exam Invigilation & Room Seating

Education & training · `fl-166-exam-invigilation-seating`

**Preserve this rule.** A candidate booked for overlapping papers appears on the exception list.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C217 | To FL-231 · Staff Rostering & Shift Swaps | Roster invigilator | Restricted | session_ref, room_ref, role_ref, start_at, end_at |

## FL-167 · Apprenticeship Work Log & Supervisor Sign-Off

Education & training · `fl-167-apprenticeship-work-log`

**Preserve this rule.** Editing approved hours creates a new review without rewriting the signed record.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C218 | To FL-164 · Workplace Training Competency Matrix | Review approved learning evidence | Restricted | apprentice_ref, category_ref, decision_ref, verified_at |
| C402 | To FL-234 · Timesheet Approval & Project Cost Allocation | Draft approved apprentice time | Restricted | worker_ref, job_ref, duration_min |

## FL-168 · School Uniform Ordering & Collection

Education & training · `fl-168-school-uniform-orders`

**Preserve this rule.** An exchange restores the returned size and removes the newly issued size.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C219 | To FL-244 · Customer Order Pickup & Collection Queue | Stage uniform collection | Restricted | order_ref, bag_count, ready_at |
| C403 | To FL-249 · Supplier Catalogue & Reorder Comparison | Replenish uniform stock | Propose | product_ref, variant_ref, quantity, unit |

## FL-169 · Short Course Waitlists & Attendance Certificates

Education & training · `fl-169-short-course-waitlists`

**Preserve this rule.** A person below the configured attendance threshold remains in the review queue.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C220 | To FL-164 · Workplace Training Competency Matrix | Review course completion | Restricted | worker_ref, skill_ref, certificate_ref, issued_at |
| C401 | From FL-164 · Workplace Training Competency Matrix | Show training demand | Lookup | skill_ref, role_ref |

## FL-170 · School Resource Kit Checkout

Education & training · `fl-170-school-resource-kits`

**Preserve this rule.** A returned box missing a required controller cannot be issued as complete.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C221 | To FL-249 · Supplier Catalogue & Reorder Comparison | Source missing kit piece | Propose | kit_ref, component_ref, quantity, unit |
| C404 | To FL-097 · Machine Maintenance & Spare Parts Planning | Repair resource kit | Propose | kit_ref, component_ref, fault_code |

## FL-171 · Sports Team Fixtures & Player Availability

Sport & recreation · `fl-171-sports-team-fixtures`

**Preserve this rule.** A player declining after selection leaves a vacancy for the coach.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C222 | To FL-180 · Community Sports Equipment & Uniform Issue | Reserve match gear | Propose | team_ref, fixture_ref, equipment_ref, quantity, unit |
| C229 | From FL-178 · Bowling League Lineups & Standings | Show league fixture | Lookup | fixture_ref, team_ref, start_at, venue_ref |
| C232 | From FL-181 · Club Membership & Renewal Administration | Check team membership | Restricted | member_ref, season_ref, active_flag |

## FL-172 · Tennis Court Bookings & Social Rotation

Sport & recreation · `fl-172-tennis-social-rotation`

**Preserve this rule.** With nine players on two doubles courts exactly one sits out each round.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C223 | To FL-188 · Community Hall Recurring User Administration | Request court time | Propose | court_ref, booking_ref, start_at, end_at |
| C405 | To FL-182 · Volunteer Shift & Availability Coordination | Staff social round | Propose | round_ref, role_ref, start_at, end_at |
| C411 | From FL-181 · Club Membership & Renewal Administration | Check court membership | Restricted | member_ref, active_flag |

## FL-173 · Golf Competition Tee Sheets & Results

Sport & recreation · `fl-173-golf-competition-tee-sheets`

**Preserve this rule.** An unentered hole remains blank rather than improving a player’s total.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C224 | To FL-182 · Volunteer Shift & Availability Coordination | Staff tee start | Propose | event_ref, checkpoint_ref, start_at, end_at |
| C406 | To FL-188 · Community Hall Recurring User Administration | Reserve clubhouse | Propose | venue_ref, start_at, end_at |

## FL-174 · Swimming School Class Progression

Sport & recreation · `fl-174-swimming-school-progression`

**Preserve this rule.** A level change transfers future bookings without duplicating prior attendance.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C225 | To FL-245 · Business Appointment Cancellation Waitlist | Offer vacated class place | Restricted | service_code, level_ref, start_at, capacity_count |
| C407 | To FL-245 · Business Appointment Cancellation Waitlist | Offer released place after transfer | Restricted | service_code, start_at, capacity_count |

## FL-175 · Martial Arts Grading & Belt Records

Sport & recreation · `fl-175-martial-arts-grading`

**Preserve this rule.** An invitation to grading never automatically awards a higher rank.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C226 | To FL-249 · Supplier Catalogue & Reorder Comparison | Source belt quantities after decision | Propose | belt_size, quantity, unit |

## FL-176 · Community Race Entries & Timing

Sport & recreation · `fl-176-community-race-timing`

**Preserve this rule.** Two runners finishing together in different waves receive different elapsed times.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C082 | From FL-050 · Motorcycle Group Ride Coordination | Stage timed ride wave | Propose | ride_ref, wave_ref, start_at, capacity_count |
| C227 | To FL-182 · Volunteer Shift & Availability Coordination | Staff race checkpoint | Propose | event_ref, wave_ref, role_ref, start_at, end_at |
| C408 | To FL-244 · Customer Order Pickup & Collection Queue | Stage race packet | Restricted | bib_ref, order_ref, ready_at |

## FL-177 · Indoor Climbing Route Setting

Sport & recreation · `fl-177-indoor-climbing-routes`

**Preserve this rule.** Replacing a route archives its feedback under the original route.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C228 | To FL-248 · Multi-Branch Opening & Closing Checklists | Prepare wall reopening checklist | Propose | section_ref, checklist_ref, scheduled_at |
| C409 | To FL-182 · Volunteer Shift & Availability Coordination | Staff route reset | Propose | section_ref, role_ref, start_at, end_at |

## FL-178 · Bowling League Lineups & Standings

Sport & recreation · `fl-178-bowling-league-standings`

**Preserve this rule.** Correcting a game recalculates standings once without duplicating the fixture.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C229 | To FL-171 · Sports Team Fixtures & Player Availability | Show league fixture | Lookup | fixture_ref, team_ref, start_at, venue_ref |

## FL-179 · Fishing Club Catch & Competition Log

Sport & recreation · `fl-179-fishing-club-catch-log`

**Preserve this rule.** An unverified catch never appears in the published standings.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C230 | To FL-182 · Volunteer Shift & Availability Coordination | Staff fishing event | Propose | event_ref, duty_ref, start_at, end_at |
| C410 | From FL-181 · Club Membership & Renewal Administration | Check angler membership | Restricted | member_ref, active_flag |

## FL-180 · Community Sports Equipment & Uniform Issue

Sport & recreation · `fl-180-sports-equipment-issue`

**Preserve this rule.** A jersey reassigned after return is owed only by the current holder.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C222 | From FL-171 · Sports Team Fixtures & Player Availability | Reserve match gear | Propose | team_ref, fixture_ref, equipment_ref, quantity, unit |
| C231 | To FL-243 · Business Asset Register & QR Labels | Reconcile returned stock | Propose | asset_ref, team_ref, quantity, returned_at, unit |

## FL-181 · Club Membership & Renewal Administration

Community organisations & membership · `fl-181-club-membership-renewals`

**Preserve this rule.** Renewing a family covers linked dependants without creating duplicate fees.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C232 | To FL-171 · Sports Team Fixtures & Player Availability | Check team membership | Restricted | member_ref, season_ref, active_flag |
| C310 | To FL-008 · Community Toy & Game Library | Verify household eligibility | Restricted | member_ref, active_flag |
| C410 | To FL-179 · Fishing Club Catch & Competition Log | Check angler membership | Restricted | member_ref, active_flag |
| C411 | To FL-172 · Tennis Court Bookings & Social Rotation | Check court membership | Restricted | member_ref, active_flag |
| C414 | To FL-186 · Community Garden Plot Allocation | Verify garden membership | Restricted | member_ref, active_flag |

## FL-182 · Volunteer Shift & Availability Coordination

Community organisations & membership · `fl-182-volunteer-shift-coordination`

**Preserve this rule.** A volunteer cannot count towards coverage at two sites at the same time.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C083 | From FL-050 · Motorcycle Group Ride Coordination | Staff ride checkpoint | Propose | checkpoint_ref, role_ref, start_at, end_at |
| C224 | From FL-173 · Golf Competition Tee Sheets & Results | Staff tee start | Propose | event_ref, checkpoint_ref, start_at, end_at |
| C227 | From FL-176 · Community Race Entries & Timing | Staff race checkpoint | Propose | event_ref, wave_ref, role_ref, start_at, end_at |
| C230 | From FL-179 · Fishing Club Catch & Competition Log | Staff fishing event | Propose | event_ref, duty_ref, start_at, end_at |
| C233 | To FL-190 · Community Radio Programme & Studio Roster | Propose presenter cover | Restricted | volunteer_ref, shift_ref, start_at, end_at |
| C236 | From FL-185 · Committee Meetings & Action Minutes | Request volunteers for action | Propose | action_ref, role_ref, shift_date, duration_min |
| C237 | From FL-186 · Community Garden Plot Allocation | Staff garden duty | Propose | plot_ref, duty_ref, start_at, end_at |
| C339 | From FL-063 · Guided Tour Departures & Guest Lists | Staff tour departure | Propose | departure_ref, role_ref, start_at, end_at |
| C405 | From FL-172 · Tennis Court Bookings & Social Rotation | Staff social round | Propose | round_ref, role_ref, start_at, end_at |
| C409 | From FL-177 · Indoor Climbing Route Setting | Staff route reset | Propose | section_ref, role_ref, start_at, end_at |

## FL-183 · Food Pantry Parcel Distribution

Community organisations & membership · `fl-183-food-pantry-parcels`

**Preserve this rule.** A cancelled collection returns reserved goods to available stock.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C234 | To FL-187 · Charity Donation Sorting & Distribution | Request pantry supply | Propose | product_ref, quantity, unit, need_date |
| C412 | To FL-245 · Business Appointment Cancellation Waitlist | Offer anonymous collection window | Restricted | slot_ref, start_at, duration_min |

## FL-184 · Community Grant Applications & Review

Community organisations & membership · `fl-184-community-grant-review`

**Preserve this rule.** A conflicted reviewer cannot access the application or contribute a score.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C235 | To FL-185 · Committee Meetings & Action Minutes | Record award follow-up | Finance | award_ref, round_ref, amount_minor, currency |
| C413 | To FL-185 · Committee Meetings & Action Minutes | List grant deadline | Lookup | round_ref, closing_at |

## FL-185 · Committee Meetings & Action Minutes

Community organisations & membership · `fl-185-committee-meetings-minutes`

**Preserve this rule.** Closing an action removes it from future agendas without changing old minutes.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C235 | From FL-184 · Community Grant Applications & Review | Record award follow-up | Finance | award_ref, round_ref, amount_minor, currency |
| C236 | To FL-182 · Volunteer Shift & Availability Coordination | Request volunteers for action | Propose | action_ref, role_ref, shift_date, duration_min |
| C413 | From FL-184 · Community Grant Applications & Review | List grant deadline | Lookup | round_ref, closing_at |
| C445 | From FL-238 · Staff Suggestions & Improvement Trials | Propose anonymous trial review | Restricted | trial_token, measure_code |

## FL-186 · Community Garden Plot Allocation

Community organisations & membership · `fl-186-community-garden-plots`

**Preserve this rule.** A released half-plot leaves the other member’s allocation intact.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C175 | From FL-124 · Community Compost Drop-Off & Batch Tracking | Allocate compost | Propose | plot_ref, batch_ref, quantity, unit |
| C237 | To FL-182 · Volunteer Shift & Availability Coordination | Staff garden duty | Propose | plot_ref, duty_ref, start_at, end_at |
| C414 | From FL-181 · Club Membership & Renewal Administration | Verify garden membership | Restricted | member_ref, active_flag |

## FL-187 · Charity Donation Sorting & Distribution

Community organisations & membership · `fl-187-charity-donation-sorting`

**Preserve this rule.** Items awaiting assessment cannot be promised on a collection manifest.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C181 | From FL-130 · Appliance Reuse & Donation Workshop | Reserve cleared donation | Restricted | item_ref, placement_ref, cleared_at |
| C234 | From FL-183 · Food Pantry Parcel Distribution | Request pantry supply | Propose | product_ref, quantity, unit, need_date |
| C238 | To FL-033 · Courier Dispatch & Proof of Delivery | Route donation pickup | Restricted | pickup_ref, parcel_count, window_at |

## FL-188 · Community Hall Recurring User Administration

Community organisations & membership · `fl-188-community-hall-bookings`

**Preserve this rule.** A single cancelled Tuesday leaves all other weekly bookings intact.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C102 | From FL-067 · Group Retreat Rooming & Activity Planner | Hold retreat space | Propose | retreat_ref, space_ref, start_at, end_at |
| C189 | From FL-138 · Dog Training Class Progress & Homework | Request training venue | Propose | cohort_ref, space_ref, start_at, end_at |
| C212 | From FL-161 · Dance School Enrolments & Costumes | Request rehearsal space | Restricted | class_ref, space_ref, start_at, end_at |
| C223 | From FL-172 · Tennis Court Bookings & Social Rotation | Request court time | Propose | court_ref, booking_ref, start_at, end_at |
| C239 | To FL-219 · Meeting Room AV Support & Equipment Checks | Prepare hall equipment | Propose | session_ref, room_ref, start_at, end_at |
| C305 | From FL-002 · Party Hire Package Planning | Show event delivery window | Lookup | booking_ref, space_ref, start_at, end_at |
| C333 | From FL-055 · Coworking Desks & Meeting Room Credits | Reserve linked event space | Propose | space_ref, start_at, end_at |
| C406 | From FL-173 · Golf Competition Tee Sheets & Results | Reserve clubhouse | Propose | venue_ref, start_at, end_at |
| C415 | To FL-195 · Conference Programme & Speaker Submissions | Show venue closure | Lookup | room_ref, start_at, end_at |
| C416 | From FL-191 · Wedding Seating & Guest Responses | Update hall attendance count | Restricted | event_ref, guest_count |

## FL-189 · Fundraising Pledges & Sponsorship Benefits

Community organisations & membership · `fl-189-fundraising-pledges-benefits`

**Preserve this rule.** A pledge without a receipt contributes nothing to cash received.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C240 | To FL-033 · Courier Dispatch & Proof of Delivery | Dispatch benefit after clearance | Restricted | fulfilment_ref, parcel_count |

## FL-190 · Community Radio Programme & Studio Roster

Community organisations & membership · `fl-190-community-radio-roster`

**Preserve this rule.** A presenter substitution changes one broadcast without changing the series owner.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C233 | From FL-182 · Volunteer Shift & Availability Coordination | Propose presenter cover | Restricted | volunteer_ref, shift_ref, start_at, end_at |
| C241 | To FL-204 · Podcast Episode Production & Guest Coordination | Prepare episode from show | Propose | show_ref, slot_ref, air_at, duration_min |

## FL-191 · Wedding Seating & Guest Responses

Events & entertainment · `fl-191-wedding-seating-guests`

**Preserve this rule.** A declined guest releases their seat and leaves the meal totals.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C242 | To FL-078 · Restaurant Set Menu Preorders | Supply aggregate meal totals | Restricted | event_ref, meal_code, portions_count |
| C416 | To FL-188 · Community Hall Recurring User Administration | Update hall attendance count | Restricted | event_ref, guest_count |

## FL-192 · Festival Stallholder Applications & Site Allocation

Events & entertainment · `fl-192-festival-stallholders`

**Preserve this rule.** Two adjacent allocations cannot consume the same pitch.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C118 | From FL-079 · Food Truck Pitch & Prep Planning | Request pitch utilities | Propose | pitch_ref, power_qty, unit, arrival_at |
| C121 | From FL-080 · Reusable Cup Deposit & Return Management | Show cup return points | Lookup | station_ref, location_ref, open_at |
| C243 | To FL-198 · Exhibition Stand Orders & Contractor Access | Draft exhibitor services | Propose | pitch_ref, exhibitor_ref, service_code, start_at |
| C417 | To FL-237 · Workplace Visitor & Contractor Sign-In | Prepare stall access | Restricted | allocation_ref, arrival_at |

## FL-193 · Live Music Booking & Artist Settlements

Events & entertainment · `fl-193-live-music-bookings`

**Preserve this rule.** Converting a hold to a confirmed show identifies competing holds for release.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C244 | To FL-194 · Stage Crew Calls & Production Cues | Set up production | Propose | show_ref, venue_ref, doors_at, start_at |
| C418 | To FL-201 · Printing & Signage Proof Approvals | Print cleared show poster | Propose | show_ref, artwork_ref, quantity, unit |

## FL-194 · Stage Crew Calls & Production Cues

Events & entertainment · `fl-194-stage-crew-cues`

**Preserve this rule.** Inserting a cue into a draft does not renumber the issued performance sheet.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C214 | From FL-163 · Music Teacher Practice & Recital Planner | Stage recital call | Restricted | recital_ref, slot_ref, stage_ref, start_at |
| C244 | From FL-193 · Live Music Booking & Artist Settlements | Set up production | Propose | show_ref, venue_ref, doors_at, start_at |
| C245 | To FL-231 · Staff Rostering & Shift Swaps | Roster stage crew | Propose | production_ref, role_ref, start_at, end_at |
| C419 | From FL-195 · Conference Programme & Speaker Submissions | Stage speaker call | Restricted | session_ref, room_ref, start_at, end_at |

## FL-195 · Conference Programme & Speaker Submissions

Events & entertainment · `fl-195-conference-programme`

**Preserve this rule.** A speaker cannot be scheduled in simultaneous sessions on different tracks.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C246 | To FL-219 · Meeting Room AV Support & Equipment Checks | Prepare conference AV | Propose | session_ref, room_ref, start_at, end_at |
| C415 | From FL-188 · Community Hall Recurring User Administration | Show venue closure | Lookup | room_ref, start_at, end_at |
| C419 | To FL-194 · Stage Crew Calls & Production Cues | Stage speaker call | Restricted | session_ref, room_ref, start_at, end_at |

## FL-196 · Party Entertainment Enquiries & Performer Scheduling

Events & entertainment · `fl-196-party-entertainment`

**Preserve this rule.** Travel time prevents confirmation of an unreachable back-to-back booking.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C247 | To FL-002 · Party Hire Package Planning | Reserve party props | Propose | booking_ref, kit_ref, start_at, end_at |
| C420 | To FL-231 · Staff Rostering & Shift Swaps | Roster entertainer | Propose | booking_ref, role_ref, start_at, end_at |

## FL-197 · Photo Booth Hire & Event Templates

Events & entertainment · `fl-197-photo-booth-hire`

**Preserve this rule.** An outdated proof cannot replace the approved artwork in the setup sheet.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C248 | To FL-001 · Equipment Hire & Rental Management | Request booth equipment | Propose | event_ref, equipment_ref, start_at, end_at |
| C421 | To FL-201 · Printing & Signage Proof Approvals | Print approved booth design | Propose | layout_ref, revision_ref, quantity, unit |

## FL-198 · Exhibition Stand Orders & Contractor Access

Events & entertainment · `fl-198-exhibition-stand-orders`

**Preserve this rule.** Cancelling one exhibitor’s furniture removes only their units from the supplier total.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C243 | From FL-192 · Festival Stallholder Applications & Site Allocation | Draft exhibitor services | Propose | pitch_ref, exhibitor_ref, service_code, start_at |
| C249 | To FL-237 · Workplace Visitor & Contractor Sign-In | Pre-register stand contractor | Restricted | slot_ref, contractor_ref, start_at, end_at |

## FL-199 · Independent Cinema Screenings & Seat Reservations

Events & entertainment · `fl-199-independent-cinema-seats`

**Preserve this rule.** Two counters selling the same seat result in exactly one confirmed ticket.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C250 | To FL-219 · Meeting Room AV Support & Equipment Checks | Request screen checks | Propose | screen_ref, screening_ref, start_at, end_at |
| C422 | To FL-250 · Small Business Job Profitability Review | Attribute screening revenue | Finance | job_ref, screening_ref, revenue_minor, currency |

## FL-200 · Escape Room Sessions & Puzzle Resets

Events & entertainment · `fl-200-escape-room-sessions`

**Preserve this rule.** A missing prop prevents staff from marking the room ready.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C251 | To FL-248 · Multi-Branch Opening & Closing Checklists | Prepare room reset | Propose | room_ref, session_ref, checklist_ref, due_at |
| C423 | To FL-231 · Staff Rostering & Shift Swaps | Roster room host | Propose | room_ref, role_ref, start_at, end_at |

## FL-201 · Printing & Signage Proof Approvals

Creative production & media · `fl-201-printing-signage-proofs`

**Preserve this rule.** Approving version two never authorises printing version three.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C252 | To FL-091 · Small Factory Work Orders & Production Routing | Queue approved print job | Propose | ticket_ref, proof_ref, revision_ref, quantity, unit |
| C253 | From FL-202 · Photography Session & Image Selection | Stage licensed print | Restricted | selection_ref, release_ref, print_size, quantity, unit |
| C260 | From FL-208 · Book Editing & Manuscript Delivery | Request approved proof run | Restricted | book_ref, edition_ref, proof_ref, quantity, unit |
| C261 | From FL-209 · Advertising Space & Insertion Orders | Prepare advert proof | Propose | artwork_ref, position_ref, revision_ref, due_at |
| C344 | From FL-072 · Custom Cake Orders & Design Approval | Print approved cake topper | Propose | design_ref, revision_ref, quantity, unit |
| C418 | From FL-193 · Live Music Booking & Artist Settlements | Print cleared show poster | Propose | show_ref, artwork_ref, quantity, unit |
| C421 | From FL-197 · Photo Booth Hire & Event Templates | Print approved booth design | Propose | layout_ref, revision_ref, quantity, unit |

## FL-202 · Photography Session & Image Selection

Creative production & media · `fl-202-photography-selections`

**Preserve this rule.** An eleventh selection on a ten-image package requests approval for one extra.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C007 | To FL-003 · Camera & Lens Rental Checkout | Request shoot kit | Propose | shoot_ref, start_at, end_at, kit_ref |
| C253 | To FL-201 · Printing & Signage Proof Approvals | Stage licensed print | Restricted | selection_ref, release_ref, print_size, quantity, unit |
| C424 | To FL-203 · Video Editing Review & Timecoded Feedback | Request companion video work | Propose | project_ref, selection_ref, due_at |

## FL-203 · Video Editing Review & Timecoded Feedback

Creative production & media · `fl-203-video-editing-review`

**Preserve this rule.** A comment on cut one keeps its original timestamp after cut two is uploaded.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C254 | To FL-207 · Voice-Over Script & Pickup Management | Request line retake | Propose | cut_ref, marker_ref, line_ref, due_at |
| C257 | From FL-205 · Design Agency Briefs & Revision Allowances | Brief video edit | Propose | brief_ref, project_ref, due_date |
| C424 | From FL-202 · Photography Session & Image Selection | Request companion video work | Propose | project_ref, selection_ref, due_at |

## FL-204 · Podcast Episode Production & Guest Coordination

Creative production & media · `fl-204-podcast-production`

**Preserve this rule.** A guest biography correction updates the draft while preserving a published episode.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C241 | From FL-190 · Community Radio Programme & Studio Roster | Prepare episode from show | Propose | show_ref, slot_ref, air_at, duration_min |
| C255 | To FL-210 · Recording Studio Sessions & Mix Delivery | Reserve recording time | Propose | episode_ref, segment_ref, duration_min, due_at |
| C262 | From FL-210 · Recording Studio Sessions & Mix Delivery | Review released mix | Restricted | mix_ref, episode_ref, version_ref, released_at |
| C425 | To FL-237 · Workplace Visitor & Contractor Sign-In | Arrange guest entry | Restricted | guest_token, start_at, end_at |

## FL-205 · Design Agency Briefs & Revision Allowances

Creative production & media · `fl-205-design-agency-briefs`

**Preserve this rule.** Five comments submitted in one round consume one allowance.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C256 | To FL-213 · Website Content Collection Portal | Stage approved web content | Propose | deliverable_ref, site_ref, revision_ref, due_at |
| C257 | To FL-203 · Video Editing Review & Timecoded Feedback | Brief video edit | Propose | brief_ref, project_ref, due_date |
| C426 | To FL-242 · Online Quotes & Customer Option Selection | Offer extra deliverable | Finance | brief_ref, extra_ref, price_minor, currency |

## FL-206 · Art Gallery Exhibitions & Consignments

Creative production & media · `fl-206-art-gallery-consignments`

**Preserve this rule.** A sold original cannot be offered in another exhibition as available.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C125 | From FL-084 · Consignment Store Sales & Seller Payouts | Reconcile artwork sale | Finance | work_ref, sale_ref, amount_minor, currency |
| C258 | To FL-088 · Picture Framing Quotes & Workshop Orders | Request exhibition frame | Propose | work_ref, frame_type, width_qty, height_qty, unit |
| C427 | To FL-033 · Courier Dispatch & Proof of Delivery | Dispatch released artwork | Propose | work_ref, parcel_count, fragile_flag |

## FL-207 · Voice-Over Script & Pickup Management

Creative production & media · `fl-207-voiceover-script-pickups`

**Preserve this rule.** Changing line 18 generates a pickup for that line without reopening the entire script.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C254 | From FL-203 · Video Editing Review & Timecoded Feedback | Request line retake | Propose | cut_ref, marker_ref, line_ref, due_at |
| C259 | To FL-210 · Recording Studio Sessions & Mix Delivery | Locate selected take | Lookup | script_ref, line_ref, take_ref, revision_ref |
| C428 | To FL-210 · Recording Studio Sessions & Mix Delivery | Schedule pickup recording | Propose | script_ref, duration_min, due_at |

## FL-208 · Book Editing & Manuscript Delivery

Creative production & media · `fl-208-book-editing-manuscript`

**Preserve this rule.** Replacing a chapter file marks only its affected editing pass for review.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C260 | To FL-201 · Printing & Signage Proof Approvals | Request approved proof run | Restricted | book_ref, edition_ref, proof_ref, quantity, unit |
| C429 | To FL-223 · Translation Quotes & Bilingual Delivery | Prepare restricted translation task | Restricted | chapter_ref, revision_ref, language_code |

## FL-209 · Advertising Space & Insertion Orders

Creative production & media · `fl-209-advertising-insertion-orders`

**Preserve this rule.** A full-page booking excludes incompatible half-page placements on that page.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C261 | To FL-201 · Printing & Signage Proof Approvals | Prepare advert proof | Propose | artwork_ref, position_ref, revision_ref, due_at |
| C430 | To FL-242 · Online Quotes & Customer Option Selection | Price advertising position | Finance | order_ref, position_ref, amount_minor, currency |

## FL-210 · Recording Studio Sessions & Mix Delivery

Creative production & media · `fl-210-recording-studio-mixes`

**Preserve this rule.** Approving a radio edit does not automatically approve the full-length master.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C255 | From FL-204 · Podcast Episode Production & Guest Coordination | Reserve recording time | Propose | episode_ref, segment_ref, duration_min, due_at |
| C259 | From FL-207 · Voice-Over Script & Pickup Management | Locate selected take | Lookup | script_ref, line_ref, take_ref, revision_ref |
| C262 | To FL-204 · Podcast Episode Production & Guest Coordination | Review released mix | Restricted | mix_ref, episode_ref, version_ref, released_at |
| C428 | From FL-207 · Voice-Over Script & Pickup Management | Schedule pickup recording | Propose | script_ref, duration_min, due_at |

## FL-211 · IT Support Retainer & Hours Tracking

IT & digital services · `fl-211-it-support-retainers`

**Preserve this rule.** A 45-minute entry against two hours leaves 75 minutes.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C263 | To FL-250 · Small Business Job Profitability Review | Allocate billable support time | Finance | job_ref, ticket_ref, duration_min |
| C270 | From FL-218 · Digital Agency Maintenance Request Portal | Triage maintenance issue | Propose | request_ref, site_ref, priority_code |
| C271 | From FL-219 · Meeting Room AV Support & Equipment Checks | Triage AV fault | Propose | device_ref, room_ref, fault_code |
| C272 | From FL-220 · Shared Inbox Assignment & Response Review | Draft support case | Restricted | thread_ref, category_code, priority_code |
| C300 | From FL-248 · Multi-Branch Opening & Closing Checklists | Report branch IT issue | Propose | branch_ref, device_ref, exception_code |
| C431 | To FL-246 · Recurring Service Contract Renewals | Review retainer expiry | Finance | account_ref, plan_ref, end_date |
| C432 | From FL-212 · Domain Name & Hosting Renewal Register | Show service renewal | Lookup | client_ref, service_ref, renewal_date |

## FL-212 · Domain Name & Hosting Renewal Register

IT & digital services · `fl-212-domain-hosting-renewals`

**Preserve this rule.** Client approval alone does not advance the provider’s renewal date.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C264 | To FL-246 · Recurring Service Contract Renewals | Schedule domain decision | Finance | domain_ref, agreement_ref, renewal_date |
| C432 | To FL-211 · IT Support Retainer & Hours Tracking | Show service renewal | Lookup | client_ref, service_ref, renewal_date |

## FL-213 · Website Content Collection Portal

IT & digital services · `fl-213-website-content-portal`

**Preserve this rule.** One rejected image keeps its section incomplete without reopening accepted copy.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C256 | From FL-205 · Design Agency Briefs & Revision Allowances | Stage approved web content | Propose | deliverable_ref, site_ref, revision_ref, due_at |
| C265 | To FL-218 · Digital Agency Maintenance Request Portal | Stage content release review | Propose | site_ref, revision_ref, decision_ref, reviewed_at |

## FL-214 · Software Licence & Seat Allocation

IT & digital services · `fl-214-software-licence-seats`

**Preserve this rule.** An eleventh assignment against ten seats is rejected.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C266 | To FL-215 · Computer Deployment & Employee Handover | Check licence assignment | Restricted | seat_ref, device_ref, product_ref, status |
| C433 | To FL-246 · Recurring Service Contract Renewals | Review seat contract | Finance | contract_ref, product_ref, end_date |

## FL-215 · Computer Deployment & Employee Handover

IT & digital services · `fl-215-computer-deployment-handover`

**Preserve this rule.** Issuing a replacement leaves the old device outstanding until returned.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C266 | From FL-214 · Software Licence & Seat Allocation | Check licence assignment | Restricted | seat_ref, device_ref, product_ref, status |
| C267 | To FL-243 · Business Asset Register & QR Labels | Propose device custody | Restricted | device_ref, worker_ref, handover_at |
| C287 | From FL-235 · New Starter Desk & Access Coordination | Request starter device | Restricted | starter_ref, device_type, due_date |
| C434 | To FL-236 · Employee Departure & Property Returns | Reconcile issued accessories | Restricted | worker_ref, accessory_ref, quantity, unit |

## FL-216 · User Acceptance Testing & Release Decisions

IT & digital services · `fl-216-uat-release-decisions`

**Preserve this rule.** A passing test on an earlier build cannot satisfy a required retest.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C268 | To FL-218 · Digital Agency Maintenance Request Portal | Review release evidence | Propose | build_ref, decision_ref, decision_code, decided_at |
| C269 | From FL-217 · Data Import Mapping & Reconciliation | Display import test counts | Lookup | import_ref, scenario_ref, error_count |
| C435 | To FL-217 · Data Import Mapping & Reconciliation | Show approved validation schema | Lookup | scenario_ref, schema_ref, revision_ref |

## FL-217 · Data Import Mapping & Reconciliation

IT & digital services · `fl-217-data-import-reconciliation`

**Preserve this rule.** Input count equals exported rows plus all explicitly excluded rows.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C269 | To FL-216 · User Acceptance Testing & Release Decisions | Display import test counts | Lookup | import_ref, scenario_ref, error_count |
| C435 | From FL-216 · User Acceptance Testing & Release Decisions | Show approved validation schema | Lookup | scenario_ref, schema_ref, revision_ref |

## FL-218 · Digital Agency Maintenance Request Portal

IT & digital services · `fl-218-agency-maintenance-portal`

**Preserve this rule.** A withdrawn request cannot enter the release checklist.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C265 | From FL-213 · Website Content Collection Portal | Stage content release review | Propose | site_ref, revision_ref, decision_ref, reviewed_at |
| C268 | From FL-216 · User Acceptance Testing & Release Decisions | Review release evidence | Propose | build_ref, decision_ref, decision_code, decided_at |
| C270 | To FL-211 · IT Support Retainer & Hours Tracking | Triage maintenance issue | Propose | request_ref, site_ref, priority_code |
| C436 | To FL-242 · Online Quotes & Customer Option Selection | Prepare maintenance quote | Finance | request_ref, amount_minor, currency |

## FL-219 · Meeting Room AV Support & Equipment Checks

IT & digital services · `fl-219-meeting-room-av-checks`

**Preserve this rule.** A failed required check remains visible until a verified replacement or resolution.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C089 | From FL-055 · Coworking Desks & Meeting Room Credits | Request room AV check | Propose | room_ref, booking_ref, start_at, end_at |
| C200 | From FL-149 · Practice Room & Shared Equipment Bookings | Prepare room equipment | Restricted | room_ref, start_at, end_at, equipment_ref |
| C239 | From FL-188 · Community Hall Recurring User Administration | Prepare hall equipment | Propose | session_ref, room_ref, start_at, end_at |
| C246 | From FL-195 · Conference Programme & Speaker Submissions | Prepare conference AV | Propose | session_ref, room_ref, start_at, end_at |
| C250 | From FL-199 · Independent Cinema Screenings & Seat Reservations | Request screen checks | Propose | screen_ref, screening_ref, start_at, end_at |
| C271 | To FL-211 · IT Support Retainer & Hours Tracking | Triage AV fault | Propose | device_ref, room_ref, fault_code |
| C437 | To FL-243 · Business Asset Register & QR Labels | Register AV hardware | Propose | device_ref, room_ref, serial_no |

## FL-220 · Shared Inbox Assignment & Response Review

IT & digital services · `fl-220-shared-inbox-response-review`

**Preserve this rule.** Approving a draft never marks it as sent.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C066 | From FL-039 · Newspaper & Subscription Delivery Rounds | Triage missed paper | Propose | route_ref, miss_ref, delivery_date |
| C090 | From FL-056 · Real Estate Open Home Follow-Up | Queue opted-in follow-up | Restricted | callback_ref, listing_ref, due_at |
| C172 | From FL-121 · Commercial Waste Collection Exceptions | Triage missed service | Propose | stop_ref, exception_code, due_at |
| C272 | To FL-211 · IT Support Retainer & Hours Tracking | Draft support case | Restricted | thread_ref, category_code, priority_code |
| C438 | To FL-231 · Staff Rostering & Shift Swaps | Request queue coverage | Restricted | role_ref, start_at, duration_min |
| C448 | From FL-246 · Recurring Service Contract Renewals | Review renewal reminder | Restricted | agreement_ref, due_date |

## FL-221 · Bookkeeping Client Document Requests

Professional & advisory services · `fl-221-bookkeeping-client-docs`

**Preserve this rule.** Uploading March’s statement cannot clear the April request.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C273 | To FL-241 · Client Management & Document Portal | Request period checklist | Restricted | client_ref, period_ref, requirement_ref, due_date |

## FL-222 · Legal Matter Intake & Conflict Review

Professional & advisory services · `fl-222-legal-intake-conflict-review`

**Preserve this rule.** A potential match remains unresolved until a reviewer records a decision.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C274 | To FL-241 · Client Management & Document Portal | Prepare empty matter workspace after clearance | Restricted | matter_token, opened_date |

## FL-223 · Translation Quotes & Bilingual Delivery

Professional & advisory services · `fl-223-translation-bilingual-delivery`

**Preserve this rule.** A newly uploaded source revision reopens its corresponding translation for review.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C275 | To FL-241 · Client Management & Document Portal | Request translation deliverable | Restricted | project_token, language_code, due_at |
| C429 | From FL-208 · Book Editing & Manuscript Delivery | Prepare restricted translation task | Restricted | chapter_ref, revision_ref, language_code |

## FL-224 · Consulting Project Scope & Milestone Acceptance

Professional & advisory services · `fl-224-consulting-scope-milestones`

**Preserve this rule.** A proposed extension does not move the approved due date until accepted.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C276 | To FL-250 · Small Business Job Profitability Review | Set approved milestone budget | Finance | job_ref, milestone_ref, budget_minor, currency |
| C281 | From FL-229 · Tender Response & Submission Coordination | Stage awarded obligations | Propose | tender_ref, requirement_ref, due_date |
| C293 | From FL-241 · Client Management & Document Portal | Review deliverable signoff | Restricted | project_ref, approval_ref, revision_ref, approved_at |
| C439 | To FL-242 · Online Quotes & Customer Option Selection | Price proposed variation | Finance | job_ref, change_ref, amount_minor, currency |

## FL-225 · Insurance Claim Evidence Organisation

Professional & advisory services · `fl-225-insurance-claim-evidence`

**Preserve this rule.** One receipt shared across two items is exported once with both references.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C067 | From FL-040 · Freight Damage & Shortage Claims | Prepare claim evidence index | Finance | claim_ref, consignment_ref, loss_minor, currency |
| C073 | From FL-044 · Panel Beating Estimates & Parts Tracking | Index repair estimate | Finance | vehicle_ref, estimate_ref, amount_minor, currency |
| C277 | To FL-241 · Client Management & Document Portal | Request evidence checklist | Restricted | claim_token, request_ref, due_date |

## FL-226 · Independent Research Interview Management

Professional & advisory services · `fl-226-research-interview-management`

**Preserve this rule.** A withdrawn participant is excluded from subsequent working exports.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C278 | To FL-149 · Practice Room & Shared Equipment Bookings | Reserve anonymous interview slot | Restricted | session_token, room_ref, start_at, end_at |

## FL-227 · Business Brokerage Enquiry & Information Access

Professional & advisory services · `fl-227-brokerage-enquiry-access`

**Preserve this rule.** An enquiry alone grants no access to the private information pack.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C279 | To FL-241 · Client Management & Document Portal | Record release receipt only | Restricted | deal_token, release_ref, approved_at |

## FL-228 · Interior Design Furniture & Finish Procurement

Professional & advisory services · `fl-228-interior-furniture-procurement`

**Preserve this rule.** A partial delivery leaves the remaining units on the supplier follow-up list.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C174 | From FL-123 · Reusable Building Materials Salvage | Find reusable furniture | Lookup | item_ref, dimensions_code, condition_code, available_flag |
| C280 | To FL-034 · Furniture Delivery & Assembly Coordination | Arrange furniture installation | Propose | order_ref, room_ref, item_ref, delivery_date |
| C314 | From FL-021 · Builder Selection & Allowance Approvals | Source selected furnishing | Propose | room_ref, product_ref, quantity, unit |
| C440 | To FL-250 · Small Business Job Profitability Review | Allocate furniture expense | Finance | job_ref, receipt_ref, amount_minor, currency |

## FL-229 · Tender Response & Submission Coordination

Professional & advisory services · `fl-229-tender-response-coordination`

**Preserve this rule.** Replacing an approved attachment sends that item back for review.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C043 | From FL-023 · Subcontractor Tender Comparison | Draft bid response only for invited work | Propose | package_ref, scope_ref, closing_at |
| C281 | To FL-224 · Consulting Project Scope & Milestone Acceptance | Stage awarded obligations | Propose | tender_ref, requirement_ref, due_date |
| C315 | From FL-022 · Architectural Drawing Issue Register | Show approved drawing reference | Lookup | drawing_ref, revision_ref |

## FL-230 · Professional Induction & Mentoring Programmes

Professional & advisory services · `fl-230-induction-mentoring-programmes`

**Preserve this rule.** Private reflections never appear in the coordinator’s activity export.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C282 | To FL-235 · New Starter Desk & Access Coordination | Add induction follow-up | Restricted | starter_ref, action_ref, due_date |
| C441 | To FL-231 · Staff Rostering & Shift Swaps | Roster mentor time | Restricted | role_ref, start_at, end_at |

## FL-231 · Staff Rostering & Shift Swaps

Staffing & workplace operations · `fl-231-staff-rostering-swaps`

**Preserve this rule.** A pending swap leaves the original employee assigned until approval.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C024 | From FL-012 · Lawn Mowing & Garden Maintenance | Staff mowing round | Propose | cycle_ref, service_date, duration_min, role_ref |
| C030 | From FL-015 · Window Cleaning Quotes & Recurring Jobs | Staff cleaning run | Propose | round_ref, start_at, duration_min |
| C169 | To FL-118 · Remote Work Camp Rooms & Crew Swings | Reserve crew accommodation | Restricted | worker_ref, swing_ref, start_at, end_at |
| C204 | From FL-153 · Mobile Wedding Hair & Makeup Scheduling | Roster wedding team | Propose | event_ref, role_ref, start_at, end_at |
| C215 | From FL-164 · Workplace Training Competency Matrix | Check reviewed competency | Restricted | worker_ref, role_ref, eligibility_code, valid_until |
| C217 | From FL-166 · Exam Invigilation & Room Seating | Roster invigilator | Restricted | session_ref, room_ref, role_ref, start_at, end_at |
| C245 | From FL-194 · Stage Crew Calls & Production Cues | Roster stage crew | Propose | production_ref, role_ref, start_at, end_at |
| C283 | To FL-234 · Timesheet Approval & Project Cost Allocation | Pre-fill planned time only | Restricted | worker_ref, shift_ref, job_ref, start_at, end_at |
| C284 | From FL-232 · Casual Labour Requests & Agency Placements | Review accepted placement | Restricted | worker_ref, role_ref, site_ref, start_at, end_at |
| C292 | From FL-240 · Employee Availability & Seasonal Leave Planning | Flag approved unavailability | Restricted | worker_ref, start_at, end_at, unavailable_flag |
| C318 | From FL-028 · Construction Handover & Defect Closure | Roster defect repair | Propose | assignment_ref, role_ref, due_at, duration_min |
| C325 | From FL-039 · Newspaper & Subscription Delivery Rounds | Roster delivery run | Propose | run_ref, start_at, duration_min |
| C329 | From FL-048 · Boat Yard Haul-Out & Hardstand Bookings | Roster yard lift | Propose | lift_ref, role_ref, start_at, end_at |
| C366 | From FL-104 · Farm Machinery Contractor Scheduling | Staff machine booking | Propose | machine_ref, role_ref, start_at, end_at |
| C374 | From FL-118 · Remote Work Camp Rooms & Crew Swings | Roster room turnaround | Propose | room_ref, start_at, duration_min |
| C379 | From FL-126 · Tree Inventory & Arborist Work Requests | Schedule tree crew | Propose | site_ref, role_ref, start_at, end_at |
| C382 | From FL-131 · Pet Boarding Kennel & Cattery Reservations | Staff enclosure turnover | Propose | enclosure_ref, start_at, duration_min |
| C387 | From FL-144 · Community Transport Passenger Bookings | Roster driver shift | Restricted | trip_ref, role_ref, start_at, end_at |
| C420 | From FL-196 · Party Entertainment Enquiries & Performer Scheduling | Roster entertainer | Propose | booking_ref, role_ref, start_at, end_at |
| C423 | From FL-200 · Escape Room Sessions & Puzzle Resets | Roster room host | Propose | room_ref, role_ref, start_at, end_at |
| C438 | From FL-220 · Shared Inbox Assignment & Response Review | Request queue coverage | Restricted | role_ref, start_at, duration_min |
| C441 | From FL-230 · Professional Induction & Mentoring Programmes | Roster mentor time | Restricted | role_ref, start_at, end_at |

## FL-232 · Casual Labour Requests & Agency Placements

Staffing & workplace operations · `fl-232-casual-labour-placements`

**Preserve this rule.** Filling four of six requested positions leaves two vacancies.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C284 | To FL-231 · Staff Rostering & Shift Swaps | Review accepted placement | Restricted | worker_ref, role_ref, site_ref, start_at, end_at |
| C442 | To FL-164 · Workplace Training Competency Matrix | Show role requirements | Lookup | role_ref, skill_ref |
| C447 | From FL-240 · Employee Availability & Seasonal Leave Planning | Request uncovered shift capacity | Propose | role_ref, site_ref, start_at, end_at, shortage_count |

## FL-233 · Employee Equipment & Uniform Entitlements

Staffing & workplace operations · `fl-233-employee-uniform-entitlements`

**Preserve this rule.** Exchanging an unworn shirt for a different size uses no additional entitlement.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C285 | To FL-236 · Employee Departure & Property Returns | Reconcile uniform returns | Restricted | worker_ref, issue_ref, item_ref, quantity, unit |
| C443 | To FL-249 · Supplier Catalogue & Reorder Comparison | Replenish uniform variants | Propose | product_ref, variant_ref, quantity, unit |

## FL-234 · Timesheet Approval & Project Cost Allocation

Staffing & workplace operations · `fl-234-timesheet-project-allocation`

**Preserve this rule.** A rejected entry remains outside the approved export after other rows pass.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C026 | From FL-013 · Electrical Contractor Job & Circuit Records | Draft site timesheet | Propose | job_ref, work_date, duration_min |
| C283 | From FL-231 · Staff Rostering & Shift Swaps | Pre-fill planned time only | Restricted | worker_ref, shift_ref, job_ref, start_at, end_at |
| C286 | To FL-250 · Small Business Job Profitability Review | Import approved labour cost | Finance | job_ref, period_ref, duration_min, cost_minor, currency |
| C356 | From FL-091 · Small Factory Work Orders & Production Routing | Draft factory timesheet | Propose | job_ref, operation_ref, duration_min |
| C388 | From FL-145 · Home Support Visit & Service Hours | Draft approved visit time | Restricted | worker_ref, job_ref, duration_min |
| C389 | From FL-146 · Interpreter Bookings for Health Services | Draft interpreter time | Restricted | worker_ref, job_ref, duration_min |
| C402 | From FL-167 · Apprenticeship Work Log & Supervisor Sign-Off | Draft approved apprentice time | Restricted | worker_ref, job_ref, duration_min |

## FL-235 · New Starter Desk & Access Coordination

Staffing & workplace operations · `fl-235-new-starter-desk-access`

**Preserve this rule.** Moving the start date recalculates open deadlines and preserves completed tasks.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C282 | From FL-230 · Professional Induction & Mentoring Programmes | Add induction follow-up | Restricted | starter_ref, action_ref, due_date |
| C287 | To FL-215 · Computer Deployment & Employee Handover | Request starter device | Restricted | starter_ref, device_type, due_date |
| C444 | To FL-236 · Employee Departure & Property Returns | Seed confirmed return obligations | Restricted | worker_ref, asset_ref, confirmed_at |

## FL-236 · Employee Departure & Property Returns

Staffing & workplace operations · `fl-236-employee-departure-returns`

**Preserve this rule.** One unreturned key remains outstanding after all IT tasks are closed.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C088 | From FL-054 · Physical Key Register & Borrowing | Reconcile returned staff key | Restricted | key_ref, return_ref, returned_at |
| C285 | From FL-233 · Employee Equipment & Uniform Entitlements | Reconcile uniform returns | Restricted | worker_ref, issue_ref, item_ref, quantity, unit |
| C288 | To FL-243 · Business Asset Register & QR Labels | Verify asset return | Restricted | asset_ref, receipt_ref, returned_at |
| C434 | From FL-215 · Computer Deployment & Employee Handover | Reconcile issued accessories | Restricted | worker_ref, accessory_ref, quantity, unit |
| C444 | From FL-235 · New Starter Desk & Access Coordination | Seed confirmed return obligations | Restricted | worker_ref, asset_ref, confirmed_at |

## FL-237 · Workplace Visitor & Contractor Sign-In

Staffing & workplace operations · `fl-237-workplace-visitor-signin`

**Preserve this rule.** Checking out a guest frees the assigned badge once.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C064 | From FL-038 · Mobile Storage Container Tracking | Pre-register authorised storage visit | Restricted | booking_ref, host_ref, window_at |
| C081 | From FL-049 · Vehicle Auction Intake & Lot Release | Pre-register authorised collector | Restricted | pass_ref, lot_ref, pickup_at |
| C094 | From FL-059 · Parking Space Permits & Visitor Bookings | Pre-register parking visit | Restricted | bay_ref, booking_ref, start_at, end_at |
| C249 | From FL-198 · Exhibition Stand Orders & Contractor Access | Pre-register stand contractor | Restricted | slot_ref, contractor_ref, start_at, end_at |
| C289 | To FL-059 · Parking Space Permits & Visitor Bookings | Request visitor bay | Restricted | visit_ref, bay_ref, start_at, end_at |
| C323 | From FL-036 · Warehouse Loading Dock Appointments | Prepare carrier access | Restricted | booking_ref, carrier_ref, start_at, end_at |
| C417 | From FL-192 · Festival Stallholder Applications & Site Allocation | Prepare stall access | Restricted | allocation_ref, arrival_at |
| C425 | From FL-204 · Podcast Episode Production & Guest Coordination | Arrange guest entry | Restricted | guest_token, start_at, end_at |

## FL-238 · Staff Suggestions & Improvement Trials

Staffing & workplace operations · `fl-238-staff-suggestions-trials`

**Preserve this rule.** Merging two suggestions preserves both contributors and original text.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C290 | To FL-248 · Multi-Branch Opening & Closing Checklists | Propose adopted checklist change | Propose | trial_ref, checklist_ref, effective_date |
| C445 | To FL-185 · Committee Meetings & Action Minutes | Propose anonymous trial review | Restricted | trial_token, measure_code |

## FL-239 · Work Vehicle Pool Reservations

Staffing & workplace operations · `fl-239-work-vehicle-pool`

**Preserve this rule.** A late vehicle cannot be shown as physically available for the next booking.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C010 | From FL-005 · Trailer Hire & Depot Returns | Request tow vehicle | Propose | trailer_ref, depot_ref, start_at, end_at |
| C071 | To FL-042 · Tyre Storage & Seasonal Changeovers | Identify pool vehicle | Lookup | vehicle_ref, make_code, model_code |
| C195 | From FL-144 · Community Transport Passenger Bookings | Request accessible fleet slot | Restricted | trip_ref, vehicle_type, start_at, end_at |
| C213 | From FL-162 · Driving Instructor Lesson Packages | Request lesson vehicle | Restricted | lesson_ref, vehicle_type, start_at, end_at |
| C216 | From FL-165 · School Excursion Permission & Bus Lists | Request bus capacity only | Restricted | trip_ref, seat_count, start_at, end_at |
| C291 | To FL-097 · Machine Maintenance & Spare Parts Planning | Update service reading | Propose | vehicle_ref, reading_qty, unit, recorded_at |
| C383 | From FL-135 · Mobile Dog Wash Route Scheduling | Reserve wash van | Propose | route_ref, start_at, end_at |
| C446 | To FL-250 · Small Business Job Profitability Review | Allocate pool mileage | Finance | job_ref, vehicle_ref, distance_qty, unit |

## FL-240 · Employee Availability & Seasonal Leave Planning

Staffing & workplace operations · `fl-240-employee-leave-planning`

**Preserve this rule.** A trial approval changes the preview only until the manager publishes it.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C292 | To FL-231 · Staff Rostering & Shift Swaps | Flag approved unavailability | Restricted | worker_ref, start_at, end_at, unavailable_flag |
| C447 | To FL-232 · Casual Labour Requests & Agency Placements | Request uncovered shift capacity | Propose | role_ref, site_ref, start_at, end_at, shortage_count |

## FL-241 · Client Management & Document Portal

Small business & customer service · `fl-241-client-document-portal`

**Preserve this rule.** A client changing a record identifier cannot retrieve another client’s document.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C201 | From FL-150 · Medical Records Request Administration | Request administrative follow-up only | Restricted | case_token, due_date |
| C273 | From FL-221 · Bookkeeping Client Document Requests | Request period checklist | Restricted | client_ref, period_ref, requirement_ref, due_date |
| C274 | From FL-222 · Legal Matter Intake & Conflict Review | Prepare empty matter workspace after clearance | Restricted | matter_token, opened_date |
| C275 | From FL-223 · Translation Quotes & Bilingual Delivery | Request translation deliverable | Restricted | project_token, language_code, due_at |
| C277 | From FL-225 · Insurance Claim Evidence Organisation | Request evidence checklist | Restricted | claim_token, request_ref, due_date |
| C279 | From FL-227 · Business Brokerage Enquiry & Information Access | Record release receipt only | Restricted | deal_token, release_ref, approved_at |
| C293 | To FL-224 · Consulting Project Scope & Milestone Acceptance | Review deliverable signoff | Restricted | project_ref, approval_ref, revision_ref, approved_at |

## FL-242 · Online Quotes & Customer Option Selection

Small business & customer service · `fl-242-online-quotes-options`

**Preserve this rule.** A price change after acceptance never alters the accepted amount.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C023 | From FL-012 · Lawn Mowing & Garden Maintenance | Quote optional garden work | Propose | property_ref, service_code, quantity, unit |
| C029 | From FL-015 · Window Cleaning Quotes & Recurring Jobs | Offer window package | Finance | quote_ref, property_ref, price_minor, currency |
| C034 | From FL-018 · House Painting Estimates & Colour Schedules | Build room finish option | Finance | room_ref, finish_code, area_qty, unit, price_minor, currency |
| C038 | From FL-020 · Fence Installation Quotes & Materials | Offer fence run | Finance | estimate_ref, length_qty, unit, price_minor, currency |
| C050 | From FL-027 · Roofing Quotes & Sheet Orders | Package roofing estimate | Finance | quote_ref, roof_ref, price_minor, currency |
| C055 | From FL-031 · Removalist Quotes & Moving Inventories | Issue move quote draft | Finance | move_ref, quote_ref, price_minor, currency |
| C069 | From FL-041 · Car Detailing Bookings & Vehicle Inspections | Offer approved detailing extras | Finance | vehicle_ref, extra_ref, amount_minor, currency |
| C077 | From FL-046 · Caravan Service & Accessory Installations | Draft accessory quote | Finance | caravan_ref, quote_ref, amount_minor, currency |
| C127 | From FL-085 · Bicycle Shop Custom Build Orders | Offer build choices | Finance | build_ref, option_ref, amount_minor, currency |
| C294 | To FL-250 · Small Business Job Profitability Review | Baseline accepted estimate | Finance | job_ref, quote_ref, version_ref, net_minor, tax_minor, currency |
| C298 | From FL-246 · Recurring Service Contract Renewals | Prepare renewal quote | Finance | agreement_ref, decision_ref, effective_date |
| C302 | From FL-250 · Small Business Job Profitability Review | Suggest future cost benchmark | Finance | service_code, period_ref, unit_cost_minor, currency |
| C326 | From FL-043 · Vehicle Sales Enquiries & Test Drives | Prepare vehicle offer | Finance | vehicle_ref, offer_ref, amount_minor, currency |
| C354 | From FL-088 · Picture Framing Quotes & Workshop Orders | Offer frame options | Finance | quote_ref, price_minor, currency |
| C361 | From FL-099 · Wholesale Price Lists & Customer Order Portal | Review authorised tier price | Finance | product_ref, tier_ref, price_minor, currency |
| C380 | From FL-127 · Solar Installation Enquiries & Proposal Tracking | Prepare solar options | Finance | proposal_ref, amount_minor, currency |
| C393 | From FL-152 · Nail Art Design Quotes & Appointment Timing | Prepare art option | Finance | estimate_ref, amount_minor, currency |
| C426 | From FL-205 · Design Agency Briefs & Revision Allowances | Offer extra deliverable | Finance | brief_ref, extra_ref, price_minor, currency |
| C430 | From FL-209 · Advertising Space & Insertion Orders | Price advertising position | Finance | order_ref, position_ref, amount_minor, currency |
| C436 | From FL-218 · Digital Agency Maintenance Request Portal | Prepare maintenance quote | Finance | request_ref, amount_minor, currency |
| C439 | From FL-224 · Consulting Project Scope & Milestone Acceptance | Price proposed variation | Finance | job_ref, change_ref, amount_minor, currency |

## FL-243 · Business Asset Register & QR Labels

Small business & customer service · `fl-243-business-asset-register`

**Preserve this rule.** Scanning an asset twice counts one physical item in the stocktake.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C001 | To FL-001 · Equipment Hire & Rental Management | Look up hire fleet | Lookup | asset_ref, serial_no, location_ref |
| C006 | From FL-003 · Camera & Lens Rental Checkout | Propose gear custody change | Propose | gear_ref, production_ref, due_at |
| C031 | From FL-016 · Air Conditioning Service & Warranty Register | Register commissioned unit | Propose | unit_ref, model_code, serial_no, site_ref |
| C070 | From FL-042 · Tyre Storage & Seasonal Changeovers | Reconcile tyre location | Propose | set_ref, vehicle_ref, rack_ref, moved_at |
| C153 | To FL-111 · Mine Shift Handover & Outstanding Actions | Identify shift plant | Lookup | asset_ref, plant_code, site_ref, location_ref |
| C154 | To FL-113 · Mining Equipment Component Rebuilds | Identify rebuild machine | Lookup | asset_ref, plant_code, site_ref, model_code |
| C155 | To FL-117 · Heavy Equipment Standby & Delay Analysis | Identify downtime asset | Lookup | asset_ref, plant_code, site_ref |
| C231 | From FL-180 · Community Sports Equipment & Uniform Issue | Reconcile returned stock | Propose | asset_ref, team_ref, quantity, returned_at, unit |
| C267 | From FL-215 · Computer Deployment & Employee Handover | Propose device custody | Restricted | device_ref, worker_ref, handover_at |
| C288 | From FL-236 · Employee Departure & Property Returns | Verify asset return | Restricted | asset_ref, receipt_ref, returned_at |
| C295 | To FL-249 · Supplier Catalogue & Reorder Comparison | Review count shortage | Propose | product_ref, shortage_qty, unit |
| C306 | From FL-003 · Camera & Lens Rental Checkout | Register camera gear | Propose | gear_ref, model_code, serial_no |
| C311 | From FL-010 · Musical Instrument Rental & Repairs | Register instrument | Propose | instrument_ref, serial_no |
| C336 | From FL-060 · Property Styling & Furniture Staging | Register styling inventory | Propose | piece_ref, location_ref |
| C362 | From FL-100 · Factory Tooling & Calibration Register | Show calibration status | Lookup | gauge_ref, checked_at, status |
| C372 | From FL-114 · Drill Core Tray & Sample Register | Register tray location | Propose | tray_ref, rack_ref |
| C386 | From FL-142 · Mobility Equipment Loan & Return Service | Show equipment inventory | Lookup | device_ref, model_code, serial_no |
| C437 | From FL-219 · Meeting Room AV Support & Equipment Checks | Register AV hardware | Propose | device_ref, room_ref, serial_no |

## FL-244 · Customer Order Pickup & Collection Queue

Small business & customer service · `fl-244-order-pickup-queue`

**Preserve this rule.** An already collected bag cannot be released to a second person.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C016 | From FL-008 · Community Toy & Game Library | Stage reserved toy box | Restricted | hold_ref, box_ref, ready_at |
| C109 | From FL-072 · Custom Cake Orders & Design Approval | Queue cake collection | Propose | order_ref, box_count, pickup_at |
| C113 | From FL-075 · Butcher Cut Sheets & Customer Collections | Queue prepared meat order | Propose | order_ref, pack_ref, ready_at |
| C116 | From FL-077 · Community Supported Agriculture Box Orders | Stage produce collection | Propose | box_ref, slot_ref, quantity, unit |
| C122 | From FL-081 · Clothing Alterations & Fitting Orders | Stage finished alteration | Propose | garment_ref, order_ref, ready_at |
| C123 | From FL-082 · Laundry & Dry Cleaning Order Tracking | Locate ready laundry | Propose | order_ref, rail_ref, ready_at |
| C128 | From FL-086 · Jewellery Repairs & Valuables Intake | Stage repaired item without release | Restricted | packet_ref, ready_at |
| C132 | From FL-090 · Local Shop Lay-by & Instalment Tracking | Stage paid goods | Finance | plan_ref, goods_ref, release_at |
| C198 | From FL-147 · Optical Frame Orders & Collection Tracking | Stage optical collection | Restricted | shipment_ref, order_ref, ready_at |
| C219 | From FL-168 · School Uniform Ordering & Collection | Stage uniform collection | Restricted | order_ref, bag_count, ready_at |
| C296 | To FL-247 · Customer Warranty & Return Authorisations | Confirm collection history | Restricted | order_ref, handover_ref, collected_at |
| C353 | From FL-087 · Independent Bookshop Special Orders | Stage held book | Propose | order_ref, title_ref, ready_at |
| C395 | From FL-155 · Wig & Hairpiece Custom Orders | Stage private pickup | Restricted | order_ref, ready_at |
| C408 | From FL-176 · Community Race Entries & Timing | Stage race packet | Restricted | bib_ref, order_ref, ready_at |

## FL-245 · Business Appointment Cancellation Waitlist

Small business & customer service · `fl-245-appointment-cancellation-waitlist`

**Preserve this rule.** If two offers race for one slot only one booking succeeds.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C183 | From FL-132 · Pet Grooming Styles & Repeat Bookings | Offer vacated grooming slot | Restricted | resource_ref, start_at, duration_min |
| C186 | From FL-135 · Mobile Dog Wash Route Scheduling | Offer spare route window | Lookup | route_ref, window_at, duration_min |
| C192 | From FL-141 · Allied Health Referral & Waitlist Management | Offer vacated appointment | Restricted | slot_ref, resource_ref, start_at, duration_min |
| C205 | From FL-154 · Tattoo Enquiries & Design Deposits | Offer cancelled session | Restricted | resource_ref, start_at, duration_min |
| C206 | From FL-155 · Wig & Hairpiece Custom Orders | Offer fitting opening | Restricted | service_code, start_at, duration_min |
| C208 | From FL-157 · Spa Treatment Packages & Gift Vouchers | Show cancelled package slot | Lookup | service_code, start_at, duration_min |
| C225 | From FL-174 · Swimming School Class Progression | Offer vacated class place | Restricted | service_code, level_ref, start_at, capacity_count |
| C297 | To FL-132 · Pet Grooming Styles & Repeat Bookings | Request slot revalidation | Restricted | slot_ref, booking_ref, start_at |
| C307 | From FL-004 · Costume Hire & Fitting Reservations | Offer cancelled fitting | Restricted | slot_ref, start_at, duration_min |
| C350 | From FL-081 · Clothing Alterations & Fitting Orders | Offer cancelled alteration slot | Restricted | slot_ref, start_at, duration_min |
| C384 | From FL-138 · Dog Training Class Progress & Homework | Offer vacated training place | Restricted | service_code, start_at, duration_min |
| C391 | From FL-149 · Practice Room & Shared Equipment Bookings | Offer released room | Restricted | room_ref, start_at, duration_min |
| C392 | From FL-151 · Barber Walk-In Queue & Chair Management | Offer barber cancellation | Restricted | chair_ref, start_at, duration_min |
| C399 | From FL-162 · Driving Instructor Lesson Packages | Offer cancelled lesson | Restricted | service_code, start_at, duration_min |
| C407 | From FL-174 · Swimming School Class Progression | Offer released place after transfer | Restricted | service_code, start_at, capacity_count |
| C412 | From FL-183 · Food Pantry Parcel Distribution | Offer anonymous collection window | Restricted | slot_ref, start_at, duration_min |

## FL-246 · Recurring Service Contract Renewals

Small business & customer service · `fl-246-service-contract-renewals`

**Preserve this rule.** A declined renewal leaves the current agreement intact until its end date.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C018 | From FL-009 · Portable Building & Site Office Hire | Track cabin renewal | Finance | contract_ref, site_ref, end_date |
| C020 | From FL-010 · Musical Instrument Rental & Repairs | Flag rental expiry | Finance | rental_ref, instrument_ref, end_date |
| C028 | From FL-014 · Pest Control Visit & Treatment History | Show service renewal context | Lookup | site_ref, service_code, next_date |
| C084 | From FL-051 · Self-Storage Unit Management | Track storage expiry | Finance | agreement_ref, unit_ref, end_date |
| C092 | From FL-057 · Commercial Lease Milestone Register | Review lease notice | Finance | lease_ref, milestone_ref, due_date |
| C264 | From FL-212 · Domain Name & Hosting Renewal Register | Schedule domain decision | Finance | domain_ref, agreement_ref, renewal_date |
| C298 | To FL-242 · Online Quotes & Customer Option Selection | Prepare renewal quote | Finance | agreement_ref, decision_ref, effective_date |
| C312 | From FL-016 · Air Conditioning Service & Warranty Register | Propose next service | Propose | unit_ref, service_date, next_date |
| C319 | From FL-030 · Progress Claims & Retention Tracking | Review retention reminder | Finance | contract_ref, release_date |
| C385 | From FL-139 · Aquarium Maintenance & Tank Records | Prepare service renewal | Propose | tank_ref, service_date, next_date |
| C431 | From FL-211 · IT Support Retainer & Hours Tracking | Review retainer expiry | Finance | account_ref, plan_ref, end_date |
| C433 | From FL-214 · Software Licence & Seat Allocation | Review seat contract | Finance | contract_ref, product_ref, end_date |
| C448 | To FL-220 · Shared Inbox Assignment & Response Review | Review renewal reminder | Restricted | agreement_ref, due_date |

## FL-247 · Customer Warranty & Return Authorisations

Small business & customer service · `fl-247-customer-warranty-returns`

**Preserve this rule.** Replacing one item does not mark every line on the original order returned.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C032 | From FL-016 · Air Conditioning Service & Warranty Register | Review potential warranty claim | Propose | unit_ref, warranty_ref, fault_code |
| C076 | From FL-045 · Windscreen Replacement & Mobile Fitting | Review incorrect glass supply | Propose | job_ref, part_ref, exception_code |
| C078 | From FL-046 · Caravan Service & Accessory Installations | Check installed component coverage | Lookup | component_ref, installed_date, warranty_ref |
| C296 | From FL-244 · Customer Order Pickup & Collection Queue | Confirm collection history | Restricted | order_ref, handover_ref, collected_at |
| C299 | To FL-249 · Supplier Catalogue & Reorder Comparison | Source approved replacement | Propose | product_ref, replacement_qty, unit |
| C304 | From FL-001 · Equipment Hire & Rental Management | Review supplier warranty | Propose | asset_ref, inspection_ref, fault_code |
| C449 | To FL-033 · Courier Dispatch & Proof of Delivery | Dispatch authorised return | Propose | shipment_ref, parcel_count, pickup_at |

## FL-248 · Multi-Branch Opening & Closing Checklists

Small business & customer service · `fl-248-branch-opening-checklists`

**Preserve this rule.** Changing tomorrow’s template leaves yesterday’s completed checklist unchanged.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C085 | From FL-051 · Self-Storage Unit Management | Schedule unit turnover check | Propose | unit_ref, inspection_ref, due_date |
| C228 | From FL-177 · Indoor Climbing Route Setting | Prepare wall reopening checklist | Propose | section_ref, checklist_ref, scheduled_at |
| C251 | From FL-200 · Escape Room Sessions & Puzzle Resets | Prepare room reset | Propose | room_ref, session_ref, checklist_ref, due_at |
| C290 | From FL-238 · Staff Suggestions & Improvement Trials | Propose adopted checklist change | Propose | trial_ref, checklist_ref, effective_date |
| C300 | To FL-211 · IT Support Retainer & Hours Tracking | Report branch IT issue | Propose | branch_ref, device_ref, exception_code |
| C308 | From FL-006 · Portable Toilet Hire & Servicing | Schedule placement checks | Propose | site_ref, unit_ref, due_date |
| C337 | From FL-061 · Caravan Park & Campsite Reservations | Review site exception | Propose | site_ref, request_ref, priority_code |

## FL-249 · Supplier Catalogue & Reorder Comparison

Small business & customer service · `fl-249-supplier-reorder-comparison`

**Preserve this rule.** A carton of 12 for $24 compares as $2 per item before delivery.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C015 | From FL-008 · Community Toy & Game Library | Replace missing toy parts | Propose | piece_ref, box_ref, quantity, unit |
| C021 | From FL-011 · Pool Service Rounds & Customer Reports | Replenish pool supplies | Propose | product_ref, quantity, unit |
| C037 | From FL-020 · Fence Installation Quotes & Materials | Compare fence materials | Propose | component_ref, quantity, unit |
| C049 | From FL-027 · Roofing Quotes & Sheet Orders | Compare sheet suppliers | Propose | sheet_ref, quantity, unit |
| C074 | From FL-044 · Panel Beating Estimates & Parts Tracking | Compare approved replacement parts | Propose | part_ref, quantity, unit |
| C126 | From FL-085 · Bicycle Shop Custom Build Orders | Source bicycle components | Propose | build_ref, component_ref, quantity, unit |
| C129 | From FL-087 · Independent Bookshop Special Orders | Source special title | Propose | title_ref, isbn_no, quantity, unit |
| C140 | From FL-098 · Warehouse Picking & Bin Replenishment | Compare low-stock purchases | Propose | product_ref, shortage_qty, unit |
| C190 | From FL-139 · Aquarium Maintenance & Tank Records | Source tank spares | Propose | tank_ref, part_ref, quantity, unit |
| C221 | From FL-170 · School Resource Kit Checkout | Source missing kit piece | Propose | kit_ref, component_ref, quantity, unit |
| C226 | From FL-175 · Martial Arts Grading & Belt Records | Source belt quantities after decision | Propose | belt_size, quantity, unit |
| C295 | From FL-243 · Business Asset Register & QR Labels | Review count shortage | Propose | product_ref, shortage_qty, unit |
| C299 | From FL-247 · Customer Warranty & Return Authorisations | Source approved replacement | Propose | product_ref, replacement_qty, unit |
| C301 | To FL-092 · Bill of Materials & Product Costing | Review supplier rate | Finance | component_ref, offer_ref, pack_qty, price_minor, currency, unit |
| C328 | From FL-046 · Caravan Service & Accessory Installations | Source caravan parts | Propose | component_ref, quantity, unit |
| C349 | From FL-079 · Food Truck Pitch & Prep Planning | Source forecast ingredients | Propose | ingredient_ref, quantity, unit |
| C375 | From FL-120 · Industrial Shutdown Parts Kitting | Source kit shortages | Propose | part_ref, quantity, unit |
| C390 | From FL-147 · Optical Frame Orders & Collection Tracking | Reorder frame stock | Propose | frame_ref, quantity, unit |
| C398 | From FL-160 · Made-to-Measure Suit Orders | Source selected fabric | Propose | fabric_ref, length_qty, unit |
| C403 | From FL-168 · School Uniform Ordering & Collection | Replenish uniform stock | Propose | product_ref, variant_ref, quantity, unit |
| C443 | From FL-233 · Employee Equipment & Uniform Entitlements | Replenish uniform variants | Propose | product_ref, variant_ref, quantity, unit |
| C450 | To FL-250 · Small Business Job Profitability Review | Budget sourcing basket | Finance | job_ref, basket_ref, amount_minor, currency |

## FL-250 · Small Business Job Profitability Review

Small business & customer service · `fl-250-job-profitability-review`

**Preserve this rule.** A proposed extra contributes no revenue until the customer accepts it.

| Route | Data flow | Task | Mode | Maximum payload |
|---|---|---|---|---|
| C003 | From FL-001 · Equipment Hire & Rental Management | Attribute approved hire cost to job | Finance | job_ref, charge_minor, currency |
| C022 | From FL-011 · Pool Service Rounds & Customer Reports | Cost completed service time | Finance | job_ref, duration_min, service_date |
| C036 | From FL-019 · Solar Panel Cleaning & Site Portfolio | Allocate cleaning time | Finance | job_ref, visit_ref, duration_min |
| C048 | From FL-026 · Flooring Measurement & Roll Allocation | Allocate flooring consumption | Finance | job_ref, material_ref, length_qty, unit |
| C054 | From FL-030 · Progress Claims & Retention Tracking | Reconcile approved progress value | Finance | job_ref, claim_ref, approved_minor, currency |
| C057 | From FL-032 · Skip Bin Hire & Collection Scheduling | Allocate disposal fee | Finance | job_ref, docket_ref, fee_minor, currency |
| C119 | From FL-079 · Food Truck Pitch & Prep Planning | Allocate pitch revenue | Finance | job_ref, revenue_minor, currency, service_date |
| C170 | From FL-119 · Contract Mining Quantity Claims | Reconcile approved contract value | Finance | job_ref, claim_ref, approved_minor, currency |
| C263 | From FL-211 · IT Support Retainer & Hours Tracking | Allocate billable support time | Finance | job_ref, ticket_ref, duration_min |
| C276 | From FL-224 · Consulting Project Scope & Milestone Acceptance | Set approved milestone budget | Finance | job_ref, milestone_ref, budget_minor, currency |
| C286 | From FL-234 · Timesheet Approval & Project Cost Allocation | Import approved labour cost | Finance | job_ref, period_ref, duration_min, cost_minor, currency |
| C294 | From FL-242 · Online Quotes & Customer Option Selection | Baseline accepted estimate | Finance | job_ref, quote_ref, version_ref, net_minor, tax_minor, currency |
| C302 | To FL-242 · Online Quotes & Customer Option Selection | Suggest future cost benchmark | Finance | service_code, period_ref, unit_cost_minor, currency |
| C309 | From FL-007 · Scaffolding Hire & Quantity Reconciliation | Allocate approved adjustment | Finance | job_ref, adjustment_ref, amount_minor, currency |
| C316 | From FL-023 · Subcontractor Tender Comparison | Budget accepted subcontract | Finance | job_ref, bid_ref, amount_minor, currency |
| C335 | From FL-058 · Holiday Home Owner Expense Statements | Attribute stay expense | Finance | job_ref, expense_ref, amount_minor, currency |
| C348 | From FL-076 · Market Stall Sales & Unsold Stock | Attribute stall revenue | Finance | job_ref, market_ref, revenue_minor, currency |
| C352 | From FL-084 · Consignment Store Sales & Seller Payouts | Allocate consignment payout | Finance | job_ref, payout_ref, amount_minor, currency |
| C365 | From FL-103 · Livestock Agistment & Paddock Billing | Reconcile boarding revenue | Finance | job_ref, period_ref, revenue_minor, currency |
| C376 | From FL-122 · Scrap Metal Purchasing & Yard Inventory | Attribute scrap revenue | Finance | job_ref, sale_ref, revenue_minor, currency |
| C394 | From FL-154 · Tattoo Enquiries & Design Deposits | Reconcile applied credit | Finance | job_ref, credit_minor, currency |
| C396 | From FL-157 · Spa Treatment Packages & Gift Vouchers | Reconcile redeemed value | Finance | job_ref, redemption_ref, amount_minor, currency |
| C422 | From FL-199 · Independent Cinema Screenings & Seat Reservations | Attribute screening revenue | Finance | job_ref, screening_ref, revenue_minor, currency |
| C440 | From FL-228 · Interior Design Furniture & Finish Procurement | Allocate furniture expense | Finance | job_ref, receipt_ref, amount_minor, currency |
| C446 | From FL-239 · Work Vehicle Pool Reservations | Allocate pool mileage | Finance | job_ref, vehicle_ref, distance_qty, unit |
| C450 | From FL-249 · Supplier Catalogue & Reorder Comparison | Budget sourcing basket | Finance | job_ref, basket_ref, amount_minor, currency |