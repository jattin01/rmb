# RMB ERP integration (read-only)

The Optimizer reads RMB's ERP through the **RMB Integration API v2.0** (15 December 2026): GET only, JSON, header `X-API-Key`. It never
sends anything to the ERP. It reads the customers, projects, mixes, truck mixers and pumps of **RMBG** (RMB Global Readymix Concrete,
Abu Dhabi) and **RMBR** (RMB Ready Concrete Manufacturing, Dubai) and links each record to the customer, project, product, truck or pump
that is already here. Nothing in our own customers, projects, products, trucks and pumps is changed by the read: the link is kept in
`erp_records`.

## The rules RMB gave (17-18 December 2026)

| Subject | Rule |
|---|---|
| Company | Every record keeps its company code (`AD_BR_CODE`). Nothing is merged across RMBG and RMBR because a code looks alike |
| Customer | `AD_BR_CODE` + `SALES_CUS_CUSTOMER_CODE`; one business can have a separate customer in each company |
| Mix | product company + product code + contract company, inside `AD_CM_COMPANY_CODE`. The same product code for another contract company is another record |
| Trucks and pumps | no company field: the company is the one of the **current** station (`SALES_STN_STATION_CODE_CURRENT`, an asset transfer moves a vehicle) |
| Fleet number | the TM Code (`FA_FAM_ASSET_CODE`) and the TM Reference (`FA_FAM_REF_CODE`), both compared |
| Status | `ACTIVE`, `INACTIVE`, `BLOCKED`; delete flag 0 = available, 1 = deleted. A record that leaves the ERP is marked gone, never deleted |
| Customer mobile | not taken from the ERP: our admin enters it (the customer app signs in with the mobile saved on our customer) |

## Settings > ERP

1. **Connection:** the ERP key (stored encrypted, never shown again), the address (default `https://rmb-api.rmbreadymix.com`) and the
   "Read from the ERP" switch. **Test connection** reads one record of five resources and shows how many records the ERP has.
2. **Companies:** the company here of `RMBG` and of `RMBR`.
3. **Trucks and pumps:** the company (and plant) of each **station** code, and the fleet number field (default: TM Code and TM Reference).
4. **Read from the ERP now**, and **See the records**: the customers, projects, mixes, trucks and pumps the ERP gave, with their status,
   what each is linked to, and a box to link or unlink one by hand.

A record is linked **by itself only when the match is clear**: code and name (customers, projects), the product code in the same company
(mixes), the fleet number in the company of the current station (trucks, pumps). When two could be it, or it is already linked to
another record of the company, it stays for a person (`ambiguous`). A linked truck whose current station moves to another company keeps its
link and is flagged (`moved_company`).

## Commands

| Command | What it does |
|---|---|
| `php artisan erp:sync [customers projects mixes truck-mixers pumps] [--force]` | reads in full and links; the scheduler runs it every three hours when reading is switched on |
| `php artisan erp:check [--no-network] [--rate]` | the 20 acceptance checks of section 15 of RMB's document, PASS / FAIL / SKIP for each |
| `php artisan erp:explore` | what the ERP really gives: counts per company, status values, stations, contacts, what matches ours, whether only changed records can be read |
| `php artisan erp:mock-sync [--clear]` | fills the records from the mock ERP so the screens can be looked at without the key (not in production, not with a real key saved) |

## The day the key arrives

1. Settings > ERP: save the key (and the address RMB confirms), **Test connection**.
2. `php artisan erp:check`: all 20 should pass (check 18 only with `--rate`). Send the table to RMB.
3. `php artisan erp:explore`: read it with the planners. It answers most open questions from the data itself.
4. Settings > ERP: choose the company of RMBG and RMBR, the company (and plant) of each station the explore listed.
5. **Read from the ERP now**, open the records screen, link what is left by hand, then switch "Read from the ERP" on.

## Still open with RMB

- The API key and the public endpoint (RMB is finishing its security set-up).
- The **Plant Master** (RMB will add it to the API): stations to plant names and companies.
- The **Sales Contract** is the reference for the mix and company/customer relationship but is not one of the 8 resources.
- Reading only the changed records: RMB's answer says to use the Updated Date, the API document says equality filters only.
  `erp:explore` tries both and shows the answer. Until then the app reads the full list.

## Mock ERP

`ERP_MOCK_ENABLED=true` (never in production) serves a copy of the API at `/mock-erp/api/v1/{resource}` with made-up records that follow
the document (401, 400, 422, 429, the envelope `{data,total,limit,offset}`). The tests use it, and `erp:mock-sync` fills the screens from it.
