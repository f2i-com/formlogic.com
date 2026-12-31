# FormLogic app catalogue

All 500 apps listed at [formlogic.com/packs](https://formlogic.com/packs) are in this repository:

- **471 apps** are in [`apps`](apps), an exact copy of the catalogue formlogic.com serves (31 December 2026).
- **29 apps** come with every FormLogic release and are in [`formlogic/backend/resources/softn-packs`](../formlogic/backend/resources/softn-packs).

The 471 are not part of the FormLogic download. A self-hosted site chooses which of them to publish.

## What is in each folder

| File | Contents |
| --- | --- |
| `pack/<name>.softn` | The app. It is a ZIP file with the full source: screens, server code and database setup. |
| `pack/pack.json` | Name, description, tags, version and the SHA-256 of the `.softn` file |
| `pack/install.json` | What FormLogic sets up when the app is installed |
| `pack/preview-desktop.*`, `pack/preview-mobile.*` | Screenshots |

## Restore or publish the catalogue

1. Copy `apps` to a read-only folder outside the website, for example `/var/lib/formlogic/catalog`. Include the hidden file `.formlogic-index.json`.
2. In `api/.env`, set `PUBLISHED_SOFTN_PACKS_DIR` to that folder and `PUBLISHED_SOFTN_PACKS_REVISION` to the SHA-256 of `.formlogic-index.json`.

After changing an app, run `php bin/index-softn-projects.php <folder>` from the `api` folder to rebuild the index, then update the revision. FormLogic checks every package against the index, so Git is told in `.gitattributes` to keep these files byte for byte.

## All 500 apps

### Accommodation, tourism & travel (17)

- [Attraction Timed Entry & Live Occupancy](apps/FL-437) · FL-437
- [Caravan Park & Campsite Reservations](apps/FL-061) · FL-061
- [Charter Boat Trip & Shared Seat Sales](apps/FL-066) · FL-066
- [Group Retreat Rooming & Activity Planner](apps/FL-067) · FL-067
- [Guided Tour Departures & Guest Lists](apps/FL-063) · FL-063
- [Holiday House Linen Exchange](apps/FL-065) · FL-065
- [Hostel Bed Allocation & Room Turnover](apps/FL-062) · FL-062
- [Hotel Early Arrival & Late Checkout](apps/FL-313) · FL-313
- [Hotel Lost Property & Guest Claims](apps/FL-068) · FL-068
- [Hotel Room Block Pickup & Release](apps/FL-311) · FL-311
- [Luggage Storage & Collection Tickets](apps/FL-070) · FL-070
- [Short-Stay Double-Booking Review](apps/FL-312) · FL-312
- [StayReady](../formlogic/backend/resources/softn-packs/stayready-short-stay-softn) · included with FormLogic
- [Tour Departure Break-Even Planner](apps/FL-314) · FL-314
- [Travel Agent Itinerary & Quote Builder](apps/FL-064) · FL-064
- [Travel Credit & Cancelled Trip Rebooking](apps/FL-315) · FL-315
- [Visitor Centre Local Booking Referrals](apps/FL-069) · FL-069

### Agriculture & horticulture (18)

- [AgriLog](../formlogic/backend/resources/softn-packs/agrilog-farm-softn) · included with FormLogic
- [Allotment Water Rosters & Turn Exchanges](apps/FL-296) · FL-296
- [Beekeeping Apiary & Honey Extraction Records](apps/FL-105) · FL-105
- [Cut Flower Farm Harvest & Florist Orders](apps/FL-106) · FL-106
- [Farm Fence Line & Gate Maintenance](apps/FL-405) · FL-405
- [Farm Gate Egg Sales & Packing Register](apps/FL-107) · FL-107
- [Farm Gate Pick-Your-Own Visits](apps/FL-403) · FL-403
- [Farm Machinery Contractor Scheduling](apps/FL-104) · FL-104
- [Grain Silo Space & Delivery Slots](apps/FL-402) · FL-402
- [Hay Bale Stacks & Feed Deliveries](apps/FL-401) · FL-401
- [Irrigation Equipment & Water Usage Log](apps/FL-109) · FL-109
- [Livestock Agistment & Paddock Billing](apps/FL-103) · FL-103
- [Native Plant Reveg Orders](apps/FL-404) · FL-404
- [Orchard Picking & Bin Traceability](apps/FL-102) · FL-102
- [Plant Nursery Propagation & Bench Space](apps/FL-101) · FL-101
- [Produce Grading & Grower Sales Returns](apps/FL-297) · FL-297
- [Shearing Shed Team & Bale Records](apps/FL-110) · FL-110
- [Vineyard Harvest & Winery Intake](apps/FL-108) · FL-108

### Animal care & equestrian services (17)

- [Animal Rescue Foster & Adoption Placements](apps/FL-134) · FL-134
- [Aquarium Maintenance & Tank Records](apps/FL-139) · FL-139
- [Dog Training Class Progress & Homework](apps/FL-138) · FL-138
- [Dog Walking](apps/DogWalking) · DogWalking
- [Equestrian Rug Cleaning & Repair Orders](apps/FL-380) · FL-380
- [Equestrian Stable Boarding & Extras](apps/FL-136) · FL-136
- [Farrier Yard Visit Planner](apps/FL-378) · FL-378
- [Horse Riding School Lesson Allocation](apps/FL-133) · FL-133
- [Livestock Show Entries & Judging](apps/FL-140) · FL-140
- [Lost Pet Sightings & Reunion Cases](apps/FL-377) · FL-377
- [Mobile Dog Wash Route Scheduling](apps/FL-135) · FL-135
- [PawRoute](../formlogic/backend/resources/softn-packs/pawroute-pet-care-softn) · included with FormLogic
- [Pet Boarding Kennel & Cattery Reservations](apps/FL-131) · FL-131
- [Pet Daycare Playgroup Attendance](apps/FL-376) · FL-376
- [Pet Grooming Styles & Repeat Bookings](apps/FL-132) · FL-132
- [Pet Show Ring Calls & Class Conflicts](apps/FL-379) · FL-379
- [Pet Transport & Handover Tracking](apps/FL-137) · FL-137

### Automotive & marine services (22)

- [Boat Brokerage Sea Trial Feedback](apps/FL-399) · FL-399
- [Boat Share Usage & Owner Rotations](apps/FL-396) · FL-396
- [Boat Yard Haul-Out & Hardstand Bookings](apps/FL-048) · FL-048
- [Car Detailing Bookings & Vehicle Inspections](apps/FL-041) · FL-041
- [Caravan Service & Accessory Installations](apps/FL-046) · FL-046
- [Classic Vehicle Restoration Parts & Photo Diary](apps/FL-308) · FL-308
- [Dry Stack Launch Queue](apps/FL-398) · FL-398
- [Exchange Parts & Core Credit Recovery](apps/FL-253) · FL-253
- [Fleet Toll Charges & Trip Allocation](apps/FL-310) · FL-310
- [Marina Berth Allocation & Visitor Stays](apps/FL-047) · FL-047
- [Marine Canvas Measurement & Refit Jobs](apps/FL-397) · FL-397
- [Mechanic Workshop](../formlogic/backend/resources/softn-packs/mechanic-workshop-softn) · included with FormLogic
- [Motorcycle Group Ride Coordination](apps/FL-050) · FL-050
- [Panel Beating Estimates & Parts Tracking](apps/FL-044) · FL-044
- [Sail Loft Repair & Measurement History](apps/FL-400) · FL-400
- [Spare Parts Fitment & Cross-Reference](apps/FL-307) · FL-307
- [Tyre Storage & Seasonal Changeovers](apps/FL-042) · FL-042
- [Vehicle Auction Intake & Lot Release](apps/FL-049) · FL-049
- [Vehicle Dismantling & Salvaged Parts](apps/FL-306) · FL-306
- [Vehicle Handover Promises & Dealer Extras](apps/FL-309) · FL-309
- [Vehicle Sales Enquiries & Test Drives](apps/FL-043) · FL-043
- [Windscreen Replacement & Mobile Fitting](apps/FL-045) · FL-045

### Beauty, fashion & personal care (19)

- [Barber Walk-In Queue & Chair Management](apps/FL-151) · FL-151
- [Beauty Chair & Treatment Room Rentals](apps/FL-158) · FL-158
- [Embroidery Orders & Garment Personalisation](apps/FL-342) · FL-342
- [Fashion Range & Size Curve Planning](apps/FL-387) · FL-387
- [Fashion Sample Loans & Press Returns](apps/FL-159) · FL-159
- [Garment Pattern Grading Review](apps/FL-388) · FL-388
- [Grave Care Visit Reports](apps/FL-384) · FL-384
- [Headstone Inscription & Plot Work Orders](apps/FL-383) · FL-383
- [Laundry Faults & Refunds](apps/FL-282) · FL-282
- [Made-to-Measure Suit Orders](apps/FL-160) · FL-160
- [Memorial Service Running Order](apps/FL-381) · FL-381
- [Memorial Tribute Collection & Approval](apps/FL-382) · FL-382
- [Mobile Wedding Hair & Makeup Scheduling](apps/FL-153) · FL-153
- [Nail Art Design Quotes & Appointment Timing](apps/FL-152) · FL-152
- [Personal Styling & Wardrobe Planning](apps/FL-156) · FL-156
- [Salon Studio](../formlogic/backend/resources/softn-packs/salon-beauty-studio-softn) · included with FormLogic
- [Spa Treatment Packages & Gift Vouchers](apps/FL-157) · FL-157
- [Tattoo Enquiries & Design Deposits](apps/FL-154) · FL-154
- [Wig & Hairpiece Custom Orders](apps/FL-155) · FL-155

### Building, design & construction (19)

- [Architectural Drawing Issue Register](apps/FL-022) · FL-022
- [Builder Selection & Allowance Approvals](apps/FL-021) · FL-021
- [Building Material Submittal Register](apps/FL-413) · FL-413
- [Building Materials Take-Back & Restocking Credits](apps/FL-272) · FL-272
- [Cabinetmaking Cut Lists & Workshop Jobs](apps/FL-025) · FL-025
- [Civil Works Resident Notification Planner](apps/FL-414) · FL-414
- [Concrete Pour Bookings & Docket Reconciliation](apps/FL-024) · FL-024
- [Construction Daywork Dockets](apps/FL-412) · FL-412
- [Construction Handover & Defect Closure](apps/FL-028) · FL-028
- [Construction Lookahead & Blocker Register](apps/FL-411) · FL-411
- [Construction RFIs & Response Deadlines](apps/FL-271) · FL-271
- [Earthmoving Cut & Fill Dockets](apps/FL-262) · FL-262
- [Flooring Measurement & Roll Allocation](apps/FL-026) · FL-026
- [Progress Claims & Retention Tracking](apps/FL-030) · FL-030
- [Roofing Quotes & Sheet Orders](apps/FL-027) · FL-027
- [SitePulse](../formlogic/backend/resources/softn-packs/sitepulse-site-diary-softn) · included with FormLogic
- [Subcontractor Tender Comparison](apps/FL-023) · FL-023
- [Survey Field Records & Deliverable Tracking](apps/FL-029) · FL-029
- [Temporary Site Facilities Cost Allocation](apps/FL-415) · FL-415

### Community organisations & membership (18)

- [Charity Donation Sorting & Distribution](apps/FL-187) · FL-187
- [Club Membership & Renewal Administration](apps/FL-181) · FL-181
- [Committee Meetings & Action Minutes](apps/FL-185) · FL-185
- [Community Garden Plot Allocation](apps/FL-186) · FL-186
- [Community Garden Seed Library](apps/FL-299) · FL-299
- [Community Grant Applications & Review](apps/FL-184) · FL-184
- [Community Hall Recurring User Administration](apps/FL-188) · FL-188
- [Community Noticeboard Moderation](apps/FL-373) · FL-373
- [Community Project Participatory Budgeting](apps/FL-375) · FL-375
- [Community Radio Programme & Studio Roster](apps/FL-190) · FL-190
- [Community Time Bank](apps/FL-372) · FL-372
- [Food Pantry Parcel Distribution](apps/FL-183) · FL-183
- [Fundraising Pledges & Sponsorship Benefits](apps/FL-189) · FL-189
- [Grant Spending & Acquittal Reports](apps/FL-300) · FL-300
- [Mutual Aid Request & Supply Matching](apps/FL-374) · FL-374
- [Volunteer Mileage & Shared Trip Expenses](apps/FL-371) · FL-371
- [Volunteer Shift & Availability Coordination](apps/FL-182) · FL-182
- [Workshop Machine Bookings](apps/FL-298) · FL-298

### Creative production & media (30)

- [Advertising Space & Insertion Orders](apps/FL-209) · FL-209
- [Art Commission Slots & Approvals](apps/FL-391) · FL-391
- [Art Fair Application & Booth Portfolio](apps/FL-395) · FL-395
- [Art Gallery Exhibitions & Consignments](apps/FL-206) · FL-206
- [Artwork Conservation Treatment Records](apps/FL-393) · FL-393
- [Audiobook Chapter Retake & Delivery Audit](apps/FL-445) · FL-445
- [Book Editing & Manuscript Delivery](apps/FL-208) · FL-208
- [Book Sales & Author Royalty Statements](apps/FL-326) · FL-326
- [Caption Timing & Reading Speed Review](apps/FL-443) · FL-443
- [Design Agency Briefs & Revision Allowances](apps/FL-205) · FL-205
- [Film Location Holds & Releases](apps/FL-287) · FL-287
- [Fine Art Edition Number Register](apps/FL-392) · FL-392
- [Image Licensing & Usage Expiry](apps/FL-286) · FL-286
- [Mural Wall Survey & Colour Takeoff](apps/FL-394) · FL-394
- [Museum Object Loans & Condition Reports](apps/FL-288) · FL-288
- [Personalised Print Data Preflight](apps/FL-328) · FL-328
- [Photography Session & Image Selection](apps/FL-202) · FL-202
- [Piano Tuning & Instrument Service Rounds](apps/FL-283) · FL-283
- [Picture & Film Digitisation Orders](apps/FL-285) · FL-285
- [Podcast Episode Production & Guest Coordination](apps/FL-204) · FL-204
- [Pottery Studio Kiln Loads & Collection](apps/FL-276) · FL-276
- [Print Sheet Layout & Run Estimator](apps/FL-327) · FL-327
- [Printing & Signage Proof Approvals](apps/FL-201) · FL-201
- [Quilt Block Layout & Fabric Requirements](apps/FL-389) · FL-389
- [Radio Advertisement Play Reconciliation](apps/FL-444) · FL-444
- [Recording Studio Sessions & Mix Delivery](apps/FL-210) · FL-210
- [Serial Publication Release & Page Planning](apps/FL-330) · FL-330
- [Trophy Engraving & Award Presentation Order](apps/FL-343) · FL-343
- [Video Editing Review & Timecoded Feedback](apps/FL-203) · FL-203
- [Voice-Over Script & Pickup Management](apps/FL-207) · FL-207

### Education & training (16)

- [Apprenticeship Work Log & Supervisor Sign-Off](apps/FL-167) · FL-167
- [Class Makeup Lesson Credits](apps/FL-368) · FL-368
- [Dance School Enrolments & Costumes](apps/FL-161) · FL-161
- [Driving Instructor Lesson Packages](apps/FL-162) · FL-162
- [Exam Invigilation & Room Seating](apps/FL-166) · FL-166
- [Music Teacher Practice & Recital Planner](apps/FL-163) · FL-163
- [School Excursion Permission & Bus Lists](apps/FL-165) · FL-165
- [School Interview Evening Planner](apps/FL-366) · FL-366
- [School Resource Kit Checkout](apps/FL-170) · FL-170
- [School Uniform Ordering & Collection](apps/FL-168) · FL-168
- [Short Course Waitlists & Attendance Certificates](apps/FL-169) · FL-169
- [Textbook Class Set Distribution](apps/FL-369) · FL-369
- [Training Placement Hours & Host Capacity](apps/FL-370) · FL-370
- [Transfer Credit Review](apps/FL-367) · FL-367
- [TutorTrack](../formlogic/backend/resources/softn-packs/tutortrack-tutoring-softn) · included with FormLogic
- [Workplace Training Competency Matrix](apps/FL-164) · FL-164

### Equipment hire & lending (17)

- [Camera & Lens Rental Checkout](apps/FL-003) · FL-003
- [Community Toy & Game Library](apps/FL-008) · FL-008
- [Costume Hire & Fitting Reservations](apps/FL-004) · FL-004
- [Cross-Hire Availability & Margin Planner](apps/FL-461) · FL-461
- [Equipment Hire & Rental Management](apps/FL-001) · FL-001
- [Equipment Hire Rate Comparison](apps/FL-462) · FL-462
- [Equipment Off-Hire & Collection Disputes](apps/FL-255) · FL-255
- [Hire Fleet Utilisation](apps/FL-464) · FL-464
- [Hire Swap Continuity](apps/FL-465) · FL-465
- [Hire Yard Turnaround](apps/FL-463) · FL-463
- [Musical Instrument Rental & Repairs](apps/FL-010) · FL-010
- [Party Hire Package Planning](apps/FL-002) · FL-002
- [Plant Hire Minimum Hours & Rate Checks](apps/FL-265) · FL-265
- [Portable Building & Site Office Hire](apps/FL-009) · FL-009
- [Portable Toilet Hire & Servicing](apps/FL-006) · FL-006
- [Scaffolding Hire & Quantity Reconciliation](apps/FL-007) · FL-007
- [Trailer Hire & Depot Returns](apps/FL-005) · FL-005

### Events & entertainment (18)

- [Cinema Distributor Box Office Statements](apps/FL-436) · FL-436
- [Conference Programme & Speaker Submissions](apps/FL-195) · FL-195
- [Escape Room Sessions & Puzzle Resets](apps/FL-200) · FL-200
- [Event Hub](../formlogic/backend/resources/softn-packs/event-management-softn) · included with FormLogic
- [Exhibition Stand Orders & Contractor Access](apps/FL-198) · FL-198
- [Exhibitor Lead Routing & Follow-Up Consent](apps/FL-438) · FL-438
- [Festival Stallholder Applications & Site Allocation](apps/FL-192) · FL-192
- [Festival Wristband & Gate Reconciliation](apps/FL-289) · FL-289
- [Independent Cinema Screenings & Seat Reservations](apps/FL-199) · FL-199
- [Live Music Booking & Artist Settlements](apps/FL-193) · FL-193
- [Party Entertainment Enquiries & Performer Scheduling](apps/FL-196) · FL-196
- [Photo Booth Hire & Event Templates](apps/FL-197) · FL-197
- [Stage Crew Calls & Production Cues](apps/FL-194) · FL-194
- [Theatre Seat Sightline & Production Holds](apps/FL-439) · FL-439
- [Theatre Subscription Seat Renewals](apps/FL-440) · FL-440
- [Theatre Wardrobe & Quick Changes](apps/FL-290) · FL-290
- [VenueOps](../formlogic/backend/resources/softn-packs/venueops-venue-hire-softn) · included with FormLogic
- [Wedding Seating & Guest Responses](apps/FL-191) · FL-191

### Food production & hospitality (20)

- [Bakery Wholesale Orders & Production Runs](apps/FL-071) · FL-071
- [BrewDesk](../formlogic/backend/resources/softn-packs/brewdesk-cafe-ops-softn) · included with FormLogic
- [Butcher Cut Sheets & Customer Collections](apps/FL-075) · FL-075
- [Café Coffee Machine Placement Agreements](apps/FL-317) · FL-317
- [CaterCraft](../formlogic/backend/resources/softn-packs/catercraft-catering-softn) · included with FormLogic
- [Catering Equipment Return & Breakage Sheets](apps/FL-319) · FL-319
- [Coffee Roastery Batch & Wholesale Orders](apps/FL-073) · FL-073
- [Commercial Kitchen Station Reservations](apps/FL-318) · FL-318
- [Community Supported Agriculture Box Orders](apps/FL-077) · FL-077
- [Custom Cake Orders & Design Approval](apps/FL-072) · FL-072
- [Food Orders](apps/FoodOrders) · FoodOrders
- [Food Truck Pitch & Prep Planning](apps/FL-079) · FL-079
- [GrillStack](../formlogic/backend/resources/softn-packs/grillstack-burger-ops-softn) · included with FormLogic
- [Kitchen Waste & Portion Yield Review](apps/FL-316) · FL-316
- [Market Stall Sales & Unsold Stock](apps/FL-076) · FL-076
- [Meal Preparation Subscriptions & Packing](apps/FL-074) · FL-074
- [PassMaster](../formlogic/backend/resources/softn-packs/passmaster-restaurant-softn) · included with FormLogic
- [Restaurant Set Menu Preorders](apps/FL-078) · FL-078
- [Reusable Cup Deposit & Return Management](apps/FL-080) · FL-080
- [Takeaway Menu Availability Across Channels](apps/FL-320) · FL-320

### Health & support service administration (11)

- [Allied Health Referral & Waitlist Management](apps/FL-141) · FL-141
- [Clinic Front Desk](../formlogic/backend/resources/softn-packs/clinic-appointment-intake-softn) · included with FormLogic
- [Community Equipment Delivery & Installation](apps/FL-148) · FL-148
- [Community Transport Passenger Bookings](apps/FL-144) · FL-144
- [Dental Laboratory Case & Courier Tracking](apps/FL-143) · FL-143
- [Home Support Visit & Service Hours](apps/FL-145) · FL-145
- [Interpreter Bookings for Health Services](apps/FL-146) · FL-146
- [Medical Records Request Administration](apps/FL-150) · FL-150
- [Mobility Equipment Loan & Return Service](apps/FL-142) · FL-142
- [Optical Frame Orders & Collection Tracking](apps/FL-147) · FL-147
- [Practice Room & Shared Equipment Bookings](apps/FL-149) · FL-149

### IT & digital services (30)

- [Aokie Scenario Testing](apps/FL-441) · FL-441
- [App Upgrade Compatibility Matrix](apps/FL-338) · FL-338
- [Client Data Handover & Export Verification](apps/FL-294) · FL-294
- [Client Software Licence Rebilling](apps/FL-291) · FL-291
- [Cloud Cost Allocation](apps/FL-293) · FL-293
- [Computer Deployment & Employee Handover](apps/FL-215) · FL-215
- [Data Import Mapping & Reconciliation](apps/FL-217) · FL-217
- [Device Refresh Wave Planner](apps/FL-433) · FL-433
- [Digital Agency Maintenance Request Portal](apps/FL-218) · FL-218
- [Domain Name & Hosting Renewal Register](apps/FL-212) · FL-212
- [Electronics Trade-In Grading & Offers](apps/FL-431) · FL-431
- [Feature Retirement & Migration](apps/FL-339) · FL-339
- [Hosting Incident Impact & Service Credits](apps/FL-337) · FL-337
- [IT Equipment Disposal Evidence Register](apps/FL-432) · FL-432
- [IT Support Retainer & Hours Tracking](apps/FL-211) · FL-211
- [Meeting Room AV Support & Equipment Checks](apps/FL-219) · FL-219
- [Pronunciation Dictionary](apps/FL-442) · FL-442
- [Referral Partner Commission Review](apps/FL-340) · FL-340
- [Refurbished Computer Build Configurations](apps/FL-434) · FL-434
- [Repair Loan Pool](apps/FL-435) · FL-435
- [RepairBench](../formlogic/backend/resources/softn-packs/repairbench-device-repair-softn) · included with FormLogic
- [Shared Inbox Assignment & Response Review](apps/FL-220) · FL-220
- [Software Licence & Seat Allocation](apps/FL-214) · FL-214
- [Software Usage Allowances & Overage Review](apps/FL-336) · FL-336
- [Subscription Plan Change Preview](apps/FL-466) · FL-466
- [Support Response Deadline Calculator](apps/FL-467) · FL-467
- [User Acceptance Testing & Release Decisions](apps/FL-216) · FL-216
- [Website Content Collection Portal](apps/FL-213) · FL-213
- [Website Content Expiry & Scheduled Removal](apps/FL-295) · FL-295
- [Website Redirect & Migration Checks](apps/FL-292) · FL-292

### Manufacturing & supply (18)

- [3D Print Farm Queue & Filament Allocation](apps/FL-341) · FL-341
- [Bill of Materials & Product Costing](apps/FL-092) · FL-092
- [Custom Foam Insert & Case Layout Approval](apps/FL-345) · FL-345
- [Custom Metal Fabrication Quoting](apps/FL-093) · FL-093
- [Fabric Roll Faults & Dye Lot Matching](apps/FL-386) · FL-386
- [Factory Tooling & Calibration Register](apps/FL-100) · FL-100
- [Inventory & POs](../formlogic/backend/resources/softn-packs/inventory-purchase-orders-softn) · included with FormLogic
- [Machine Maintenance & Spare Parts Planning](apps/FL-097) · FL-097
- [Outsourced Manufacturing & Job Returns](apps/FL-279) · FL-279
- [Packaging Label Version Control](apps/FL-096) · FL-096
- [Powder Coating Batch & Colour Scheduling](apps/FL-278) · FL-278
- [Product Batch & Lot Traceability](apps/FL-094) · FL-094
- [Product Recall Response & Recovery](apps/FL-280) · FL-280
- [Small Factory Work Orders & Production Routing](apps/FL-091) · FL-091
- [Stone Slab Layout & Remnant Inventory](apps/FL-277) · FL-277
- [Supplier Sample & Specification Approval](apps/FL-095) · FL-095
- [Warehouse Picking & Bin Replenishment](apps/FL-098) · FL-098
- [Wholesale Price Lists & Customer Order Portal](apps/FL-099) · FL-099

### Mining, quarrying & heavy industry (24)

- [Contract Mining Quantity Claims](apps/FL-119) · FL-119
- [Crusher Run Yield & Downtime Costing](apps/FL-264) · FL-264
- [Crusher Wear Liner Cost/t](apps/FL-448) · FL-448
- [Drill Core Tray & Sample Register](apps/FL-114) · FL-114
- [Haul Cycle Time & Queue Analysis](apps/FL-346) · FL-346
- [Haul Road Maintenance Requests](apps/FL-116) · FL-116
- [Haul Truck Tyre Life & Position History](apps/FL-263) · FL-263
- [Heavy Equipment Standby & Delay Analysis](apps/FL-117) · FL-117
- [Industrial Shutdown Parts Kitting](apps/FL-120) · FL-120
- [Mine Conveyor Belt Roll & Splice History](apps/FL-349) · FL-349
- [Mine Dispatch Plan](apps/FL-446) · FL-446
- [Mine Equipment Hour Meter Reconciliation](apps/FL-449) · FL-449
- [Mine Fuel Tank & Bowser Reconciliation](apps/FL-261) · FL-261
- [Mine Payload Scale Comparison](apps/FL-447) · FL-447
- [Mine Shift Handover & Outstanding Actions](apps/FL-111) · FL-111
- [Mining Equipment Component Rebuilds](apps/FL-113) · FL-113
- [Ore Stockpile Movement Reconciliation](apps/FL-115) · FL-115
- [Quarry Customer Tonnage Reservations](apps/FL-348) · FL-348
- [Quarry Dispatch & Delivery Reconciliation](apps/FL-252) · FL-252
- [Quarry Reclassification](apps/FL-450) · FL-450
- [Quarry Weighbridge & Customer Dockets](apps/FL-112) · FL-112
- [Rail Consist & Wagon Load Reconciliation](apps/FL-350) · FL-350
- [Remote Work Camp Rooms & Crew Swings](apps/FL-118) · FL-118
- [Shift Production Targets & Shortfall Reasons](apps/FL-347) · FL-347

### Professional & advisory services (19)

- [Blanket Purchase Order Balance Tracker](apps/FL-352) · FL-352
- [Bookkeeping Client Document Requests](apps/FL-221) · FL-221
- [Business Brokerage Enquiry & Information Access](apps/FL-227) · FL-227
- [Consulting Project Scope & Milestone Acceptance](apps/FL-224) · FL-224
- [Contract Price Adjustment Calendar](apps/FL-353) · FL-353
- [Customer Remittance Matching](apps/FL-351) · FL-351
- [Finance OS (AU)](../formlogic/backend/resources/softn-packs/finance-os-au-softn) · included with FormLogic
- [Finance OS (US)](../formlogic/backend/resources/softn-packs/finance-os-us-softn) · included with FormLogic
- [Independent Research Interview Management](apps/FL-226) · FL-226
- [Insurance Claim Evidence Organisation](apps/FL-225) · FL-225
- [Interior Design Furniture & Finish Procurement](apps/FL-228) · FL-228
- [Invoice Disputes & Payment Promises](apps/FL-354) · FL-354
- [Legal Matter Intake & Conflict Review](apps/FL-222) · FL-222
- [Professional Induction & Mentoring Programmes](apps/FL-230) · FL-230
- [Supplier Invoice Matching](apps/FL-251) · FL-251
- [Supplier Statement Reconciliation](apps/FL-256) · FL-256
- [Tender Response & Submission Coordination](apps/FL-229) · FL-229
- [Tender Win & Loss Debriefs](apps/FL-355) · FL-355
- [Translation Quotes & Bilingual Delivery](apps/FL-223) · FL-223

### Property, strata & storage (14)

- [Apartment Move-In & Lift Bookings](apps/FL-274) · FL-274
- [Commercial Fit-Out Make-Good Tracker](apps/FL-275) · FL-275
- [Commercial Lease Milestone Register](apps/FL-057) · FL-057
- [Coworking Desks & Meeting Room Credits](apps/FL-055) · FL-055
- [Holiday Home Owner Expense Statements](apps/FL-058) · FL-058
- [Parking Space Permits & Visitor Bookings](apps/FL-059) · FL-059
- [Physical Key Register & Borrowing](apps/FL-054) · FL-054
- [Property Maintenance](../formlogic/backend/resources/softn-packs/property-maintenance-softn) · included with FormLogic
- [Property Repair Spending Approvals](apps/FL-302) · FL-302
- [Property Styling & Furniture Staging](apps/FL-060) · FL-060
- [Real Estate Open Home Follow-Up](apps/FL-056) · FL-056
- [Rental Property Condition Inspections](apps/FL-053) · FL-053
- [Self-Storage Unit Management](apps/FL-051) · FL-051
- [Strata Requests & Committee Decisions](apps/FL-052) · FL-052

### Removals, freight & delivery (26)

- [Airport Shuttle Flight Change Board](apps/FL-406) · FL-406
- [Coach Luggage Tag & Bay Register](apps/FL-407) · FL-407
- [Community Carpool Cost Sharing](apps/FL-408) · FL-408
- [Courier Dispatch & Proof of Delivery](apps/FL-033) · FL-033
- [Cross-Dock Inbound to Outbound Matching](apps/FL-423) · FL-423
- [Cycle Count & Stock Variance Investigations](apps/FL-421) · FL-421
- [Empty Return Trip Matching](apps/FL-267) · FL-267
- [Fleet Depot Charging](apps/FL-409) · FL-409
- [FleetFlow](../formlogic/backend/resources/softn-packs/fleetflow-fleet-softn) · included with FormLogic
- [Freight Consolidation & Pallet Allocation](apps/FL-035) · FL-035
- [Freight Damage & Shortage Claims](apps/FL-040) · FL-040
- [Freight Rate & Surcharge Audit](apps/FL-266) · FL-266
- [Furniture Delivery & Assembly Coordination](apps/FL-034) · FL-034
- [Import Shipment & Landed Cost Allocation](apps/FL-270) · FL-270
- [Inter-Branch Stock Transfers](apps/FL-269) · FL-269
- [Mobile Storage Container Tracking](apps/FL-038) · FL-038
- [Newspaper & Subscription Delivery Rounds](apps/FL-039) · FL-039
- [Parcel Locker Occupancy & Exceptions](apps/FL-410) · FL-410
- [Removalist Quotes & Moving Inventories](apps/FL-031) · FL-031
- [Reusable Pallet & Crate Exchange](apps/FL-037) · FL-037
- [Shipping Container Free Days & Returns](apps/FL-268) · FL-268
- [Skip Bin Hire & Collection Scheduling](apps/FL-032) · FL-032
- [Warehouse Loading Dock Appointments](apps/FL-036) · FL-036
- [Warehouse Packaging Material Planner](apps/FL-424) · FL-424
- [Warehouse Quarantine & Stock Release](apps/FL-425) · FL-425
- [Warehouse Slotting Review](apps/FL-422) · FL-422

### Retail & specialist shops (29)

- [Bicycle Shop Custom Build Orders](apps/FL-085) · FL-085
- [Bridal Boutique Orders & Dress Fittings](apps/FL-089) · FL-089
- [Clothing Alterations & Fitting Orders](apps/FL-081) · FL-081
- [Co-op Ad Claims](apps/FL-453) · FL-453
- [Consignment Store Sales & Seller Payouts](apps/FL-084) · FL-084
- [CounterFlow](../formlogic/backend/resources/softn-packs/counterflow-retail-ops-softn) · included with FormLogic
- [Customer Backorder Allocation](apps/FL-259) · FL-259
- [Customer Special Order Substitution Offers](apps/FL-324) · FL-324
- [Florist Orders & Timed Deliveries](apps/FL-083) · FL-083
- [Independent Bookshop Special Orders](apps/FL-087) · FL-087
- [Jewellery Repairs & Valuables Intake](apps/FL-086) · FL-086
- [Laundry & Dry Cleaning Order Tracking](apps/FL-082) · FL-082
- [Local Shop Lay-by & Instalment Tracking](apps/FL-090) · FL-090
- [Loyalty Stamps](apps/FL-452) · FL-452
- [Marketplace Payout Reconciliation](apps/FL-257) · FL-257
- [Newsagent Unsold Issue Returns](apps/FL-329) · FL-329
- [Online Order Edit & Fulfilment Lock](apps/FL-420) · FL-420
- [Online Promotion Stacking Preview](apps/FL-418) · FL-418
- [Picture Framing Quotes & Workshop Orders](apps/FL-088) · FL-088
- [Preorder Campaigns & MOQ](apps/FL-322) · FL-322
- [Product Bundle Stock Availability](apps/FL-417) · FL-417
- [Product Review Issue Trends](apps/FL-419) · FL-419
- [Retail Display Space & Supplier Promotions](apps/FL-325) · FL-325
- [Retail Gift Registry & Group Contributions](apps/FL-321) · FL-321
- [Shop Footfall Conversion](apps/FL-455) · FL-455
- [Shop Markdown & Shelf Label Verification](apps/FL-323) · FL-323
- [Supplier Rebate & Volume Tracking](apps/FL-258) · FL-258
- [Variant Listing Readiness](apps/FL-416) · FL-416
- [Vending Machine Refill & Cash Reconciliation](apps/FL-281) · FL-281

### Small business & customer service (27)

- [Advertising Cost per Completed Booking](apps/FL-451) · FL-451
- [Aokie Receptionist](../formlogic/backend/resources/softn-packs/aokie-receptionist-softn) · included with FormLogic
- [Branch Hours & Holiday Answer Directory](apps/FL-356) · FL-356
- [Business App Finder](apps/FL-469) · FL-469
- [Business Appointment Cancellation Waitlist](apps/FL-245) · FL-245
- [Business Asset Register & QR Labels](apps/FL-243) · FL-243
- [Business Directory Listing Review](apps/FL-454) · FL-454
- [Client Management & Document Portal](apps/FL-241) · FL-241
- [Customer Contact Preference Centre](apps/FL-358) · FL-358
- [Customer Order Pickup & Collection Queue](apps/FL-244) · FL-244
- [Customer Warranty & Return Authorisations](apps/FL-247) · FL-247
- [Franchise Royalties](apps/FL-458) · FL-458
- [Franchise Territory & Lead Routing](apps/FL-456) · FL-456
- [Household Contents Distribution Register](apps/FL-385) · FL-385
- [Job & Invoice Desk](../formlogic/backend/resources/softn-packs/job-invoice-management-softn) · included with FormLogic
- [Multi-Branch Opening & Closing Checklists](apps/FL-248) · FL-248
- [Multi-Department Enquiry Handoffs](apps/FL-360) · FL-360
- [New Branch Opening Planner](apps/FL-457) · FL-457
- [Online Quotes & Customer Option Selection](apps/FL-242) · FL-242
- [Reception Answer Review & Expiry](apps/FL-359) · FL-359
- [Recurring Service Contract Renewals](apps/FL-246) · FL-246
- [Service Audits](apps/FL-459) · FL-459
- [Service Desk](../formlogic/backend/resources/softn-packs/customer-service-softn) · included with FormLogic
- [Small Business Job Profitability Review](apps/FL-250) · FL-250
- [Spreadsheet Replacement Planner](apps/FL-468) · FL-468
- [Supplier Catalogue & Reorder Comparison](apps/FL-249) · FL-249
- [Unbooked Enquiry & Lost Sales Review](apps/FL-254) · FL-254

### Sport & recreation (16)

- [Bowling League Lineups & Standings](apps/FL-178) · FL-178
- [Community Race Entries & Timing](apps/FL-176) · FL-176
- [Community Sports Equipment & Uniform Issue](apps/FL-180) · FL-180
- [Fishing Club Catch & Competition Log](apps/FL-179) · FL-179
- [FitStudio](../formlogic/backend/resources/softn-packs/fitstudio-coaching-softn) · included with FormLogic
- [Golf Competition Tee Sheets & Results](apps/FL-173) · FL-173
- [Indoor Climbing Route Setting](apps/FL-177) · FL-177
- [Martial Arts Grading & Belt Records](apps/FL-175) · FL-175
- [Pool Lane Hire & Capacity](apps/FL-333) · FL-333
- [Sailing Club Race Results & Handicap Review](apps/FL-335) · FL-335
- [Sports Ground Closures & Fixture Relocation](apps/FL-334) · FL-334
- [Sports Referee Appointments & Match Fees](apps/FL-331) · FL-331
- [Sports Team Fixtures & Player Availability](apps/FL-171) · FL-171
- [Swimming School Class Progression](apps/FL-174) · FL-174
- [Tennis Court Bookings & Social Rotation](apps/FL-172) · FL-172
- [Tournament Draws & Court Progression](apps/FL-332) · FL-332

### Staffing & workplace operations (15)

- [After-Hours Duty Handover](apps/FL-357) · FL-357
- [Casual Labour Requests & Agency Placements](apps/FL-232) · FL-232
- [Employee Availability & Seasonal Leave Planning](apps/FL-240) · FL-240
- [Employee Departure & Property Returns](apps/FL-236) · FL-236
- [Employee Equipment & Uniform Entitlements](apps/FL-233) · FL-233
- [Inter-Branch Labour Recharges](apps/FL-460) · FL-460
- [New Starter Desk & Access Coordination](apps/FL-235) · FL-235
- [OHS & QMS](../formlogic/backend/resources/softn-packs/ohs-qms-softn) · included with FormLogic
- [People Hub](../formlogic/backend/resources/softn-packs/hr-people-softn) · included with FormLogic
- [Staff Rostering & Shift Swaps](apps/FL-231) · FL-231
- [Staff Suggestions & Improvement Trials](apps/FL-238) · FL-238
- [Timesheet Approval & Project Cost Allocation](apps/FL-234) · FL-234
- [Work Vehicle Pool Reservations](apps/FL-239) · FL-239
- [Workplace Visitor & Contractor Sign-In](apps/FL-237) · FL-237
- [Workwear Repair & Replacement History](apps/FL-390) · FL-390

### Trades & home services (24)

- [Air Conditioning Service & Warranty Register](apps/FL-016) · FL-016
- [CleanShift](../formlogic/backend/resources/softn-packs/cleanshift-cleaning-softn) · included with FormLogic
- [Commercial Cleaning Scope Estimator](apps/FL-361) · FL-361
- [Electrical Contractor Job & Circuit Records](apps/FL-013) · FL-013
- [Fence Installation Quotes & Materials](apps/FL-020) · FL-020
- [Floor Care Rotation & Room Release](apps/FL-363) · FL-363
- [House Painting Estimates & Colour Schedules](apps/FL-018) · FL-018
- [Knife & Tool Sharpening Exchange Runs](apps/FL-284) · FL-284
- [Lawn Mowing & Garden Maintenance](apps/FL-012) · FL-012
- [Locksmith Key Order & Collection Register](apps/FL-017) · FL-017
- [Manufacturer Warranty Labour Claims](apps/FL-305) · FL-305
- [Office Cleaning Contract Changeovers](apps/FL-365) · FL-365
- [Pest Control Visit & Treatment History](apps/FL-014) · FL-014
- [Plumbing & Trades](../formlogic/backend/resources/softn-packs/plumbing-field-service-softn) · included with FormLogic
- [Pool Service Rounds & Customer Reports](apps/FL-011) · FL-011
- [Service Area & Call-Out Fee Lookup](apps/FL-301) · FL-301
- [Service Plan Visit Entitlements](apps/FL-303) · FL-303
- [Service Van Stock & Refill Lists](apps/FL-304) · FL-304
- [Solar Panel Cleaning & Site Portfolio](apps/FL-019) · FL-019
- [Trade Callback & Repeat Fault Analysis](apps/FL-273) · FL-273
- [Unbilled Work & Invoice Coverage](apps/FL-260) · FL-260
- [Washroom Dispenser Refill Planning](apps/FL-362) · FL-362
- [Window Cleaning Quotes & Recurring Jobs](apps/FL-015) · FL-015
- [Window Furnishing Measurements & Installation Packs](apps/FL-344) · FL-344

### Waste, utilities & environment (16)

- [Appliance Reuse & Donation Workshop](apps/FL-130) · FL-130
- [Commercial Bin Store Allocation](apps/FL-364) · FL-364
- [Commercial Energy Peak Demand Review](apps/FL-427) · FL-427
- [Commercial Utility Meter Reconciliation](apps/FL-128) · FL-128
- [Commercial Waste Collection Exceptions](apps/FL-121) · FL-121
- [Community Compost Drop-Off & Batch Tracking](apps/FL-124) · FL-124
- [Environmental Sample Collection & Custody](apps/FL-125) · FL-125
- [Event Waste Diversion Reports](apps/FL-429) · FL-429
- [Habitat Restoration Project Monitoring](apps/FL-129) · FL-129
- [Rainwater Tank Planner](apps/FL-428) · FL-428
- [Reusable Building Materials Salvage](apps/FL-123) · FL-123
- [Reusable Packaging Refill Station Sales](apps/FL-430) · FL-430
- [Scrap Metal Purchasing & Yard Inventory](apps/FL-122) · FL-122
- [Solar Generation Shortfall Review](apps/FL-426) · FL-426
- [Solar Installation Enquiries & Proposal Tracking](apps/FL-127) · FL-127
- [Tree Inventory & Arborist Work Requests](apps/FL-126) · FL-126
