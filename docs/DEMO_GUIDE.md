# Demo guide

Use the [launcher and role links](../START_HERE.md), and keep the [User guide](USER_GUIDE.md) open for control labels in both languages. Timings assume that you have signed in, paired the kiosk and prepared fictional checks ahead of time. Run Windows in LAN mode for the phone or VM demo. On one computer, use separate browser profiles for staff roles and the kiosk.

## DEMO-1 · Service Desk

Allow about **9 minutes** for the fictional workflow and **2 extra minutes** for a configured ChMeetings view.

| Elapsed | Operator and visitor actions | Expected result |
| --- | --- | --- |
| 0:00–1:00 | In the employee console select the workstation with the paired kiosk, confirm it is online, and choose **开始会话** (Start session). | The visitor screen and employee preview show the active session. |
| 1:00–3:00 | In **画面类型** (Screen type) choose **外部表单** (External form). Select **外部表单演示** (Mock external form), then **在访客屏打开表单** (Open form on visitor kiosk). In the mock, choose a time slot and **完成演示** (Finish demo). In the console choose **标记演示表单已完成** (Mark mock form completed). On the kiosk choose **请求返回服务台** (Request return to Service Desk). | The employee preview reports the launch, recorded mock completion, and return request. The employee now switches the kiosk back to a Service Desk screen. |
| 3:00–5:00 | In the console choose **开始登记** (Start registration). The visitor enters a fictional name, a fictional phone such as `202-555-0142`, a preferred language, and the registration consent, then chooses **提交登记** (Submit registration). The employee enters a **修改说明** (Correction note) asking the visitor to check the phone and selects **请访客修改** (Request correction). The visitor corrects it and resubmits. | The employee sees the draft and response in the preview. The visitor sees the correction note and their previous values. |
| 5:00–6:00 | Choose **审核通过并请访客确认** (Approve for visitor confirmation). The visitor selects **确认无误** (Confirm details). For a longer rehearsal, first select **需要修改** (I need to make changes), add a note with **添加修改说明** (Add correction note), then resubmit and approve again. | The visitor confirms the corrected version before the agreement is generated. |
| 6:00–8:00 | Choose **生成协议** (Prepare agreement) and **向访客展示协议** (Show agreement to visitor). End Veyon remote control. The visitor reads the agreement using **下一页** (Next page) and chooses **我已阅读协议** (I have read the agreement) after reading the last page. The visitor checks **我同意签署** (I agree to sign), draws a fictional mark, and chooses **确认签名** (Confirm signature). If rehearsing redraw, clear the first mark before confirming. | The kiosk displays **协议已签署** (Agreement signed). In the console open **已签 PDF** (Signed PDF) and inspect the reviewed pages and appended certificate page. |
| 8:00–9:00 | Choose **完成登记** (Complete registration), then **结束会话** (End session) and confirm. Reload the kiosk while it is on welcome. Open **会话历史** (Session history) on the employee side. | Welcome remains clean after reload. The authorized staff history contains the session and its PDFs. |

### Configured ChMeetings view

Before the demo, set the owner-approved anonymous form URL in the ignored Service Desk `.env` as `TDS_CHMEETINGS_URL`. Its format is `https://<tenant>.chmeetings.com/forms/<form>`. Include its exact HTTPS origin, `https://<tenant>.chmeetings.com`, in `TDS_KIOSK_FRAME_ORIGINS` in the launcher shell and restart. Set the same origin in the managed guest's Chromium policy. Sign in as the Service Desk administrator and open **外部表单** (External forms). If the configured ChMeetings entry is disabled, edit it, set it to **已启用** (Active), and choose **保存设置** (Save settings). Recheck activation after a demo reset. [Managed guest configuration](KIOSK_SETUP.md#build-and-boot)

At the start of Demo 1, open the configured entry through **在访客屏打开表单** (Open form on visitor kiosk) and show **演示用途：请勿提交** (Demo only. Do not submit.). Keep the live form view-only. Leave its fields untouched. Ask the visitor to use **请求返回服务台** (Request return to Service Desk), then present the mock to demonstrate completion. If the live iframe fails to load, return to Service Desk and continue with the mock. See the [Windows configuration](../tools/windows/README.md) and [WSL configuration](../tools/dev/README.md).

## DEMO-2 · Check Collect

Allow about **10 minutes** for matching and handover and **4 extra minutes** for phone submissions. Sign in as the collector and secretary in separate browser profiles. Have fictional paper checks, a printer or prepared paper prop, and the public collection QR at hand.

Start with the 100 checks at **演示收款点**. In **支票审核** (Check review), search for **现场甲** and **现场乙**. Both use check number `700001` dated June 18, 2026, with different payers and amounts of **$125.00** and **$137.50**. They start as submitted and physically unreceived. **现场丙** is a separate discrepancy example with **$86.00** on the check and **$68.00** entered. The fixture manifest lists the other exceptions and their lookup names. [Demo seed manifest](../apps/check-collect/app/CheckCollect/Fixtures/demo.json)

Generate the matching paper props in a prepared WSL checkout.

```bash
export PATH="$HOME/.config/herd-lite/bin:$PATH"
(cd apps/check-collect && php artisan tds:member-check-fixtures --demo)
```

The command writes `front.jpg` and `back.jpg` under the ignored `artifacts/phase-b/cc-member/fixtures/` directory. Print the pairs in `live_regular/` and `live_same_number/` for matching, and the pair in `live_amount_review/` if rehearsing the discrepancy. Each image has the fictional overprint and a zeroed MICR line. Save the standalone fixture pair for the live phone flow and enter its printed check details in the member form.

| Elapsed | Collector and secretary actions | Expected result |
| --- | --- | --- |
| 0:00–2:00 | Open **支票审核** (Check review). Sort by check number or search by the member’s registration reference. Compare names, number, date, amount, and photos to the sample paper. Use **标记已收到** (Mark received), then **确认核对无误** (Mark verified) and **审核通过** (Accept) on a matching record. Show **记录差异** (Record discrepancy) on a separate example if available. | Receipt, verification, and digital status appear separately. Only eligible accepted checks are available to batch. |
| 2:00–4:00 | Open **批次** (Batches), choose **新建批次** (Create batch), select the same collection location, and enter a distinctive title and **印刷报表标题** (Printed report heading), such as `端午节敬仪专用收费表`. Select and **添加支票** (Add check). If rehearsing a move, use two open batches at the same location. | **收集中** (Open) shows the accepted checks, count, total and date range. The secretary cannot see the batch yet. |
| 4:00–6:00 | Choose **生成移交报表** (Prepare handover report). Open **打印视图** (Print view) or **下载 PDF** (Download PDF) and print. Verify batch code, printed heading, revision, count and total, then sign the collector line with a fictional mark. | The batch is **待移交** (Prepared for handover). The report version on the paper matches the prepared revision. |
| 6:00–8:00 | Physically pass the sample checks and signed report to the person playing the secretary. Under **记录实物移交** (Record physical handover), select the revision on the signed paper, tick the acknowledgment, and choose **确认移交** (Confirm handover). | The collector sees **已移交总秘书处** (Submitted), with the handover recorded for that revision. |
| 8:00–10:00 | Refresh **总秘书处** (General secretary), find the batch by title or code, and open it. Inspect a check row. Choose **下载 PDF** (Download PDF), **下载 XLSX** (Download XLSX), and **下载归档 ZIP** (Download archive ZIP). | PDF and XLSX totals agree with the batch. The XLSX keeps leading zeros. The authorized archive includes the report, structured records, and available evidence and images. |

For a revision drill, use **三日香灯供养**, the prepared batch spanning three check dates. Reopen it with a reason, then prepare, print, sign and hand over the new revision. The former revision is marked **已失效** (Invalidated). In a screen-only rehearsal, stop at **待移交** (Prepared for handover) and open **端午节敬仪** on the secretary side. Its effective revision is **2**, with **30 checks** totaling **$3,581.25**. Revision **1** was invalidated, and amendment revision **3** is waiting for its own paper handover.

## Physical device rehearsal

Use a few phones on the approved demo Wi-Fi. Scan the launcher’s member QR and confirm it opens the correct collection location. In iPhone Safari and Android Chrome, photograph each side with the native picker, wait for upload, review, draw a fictional mark, and submit. Read the instruction to place the sample original in the box. Give the registration reference to the collector, who searches for it and compares the two files to the paper. On Android, repeat an upload after interrupting the connection. On iPhone, if the picker returns an unsupported file, retry with a new photo or JPEG. Test each phone’s upload and receipt independently.

For the draft-expiry check, start a separate draft on each phone, note its start time and background the browser. Return during the final 15 minutes of the 24-hour grant. Confirm the warning appears and the draft is still editable. Reopen after expiry and confirm the form explains how to start again from the location QR. If rehearsing a collector-issued correction instead, confirm that recovery directs the member to the collector.

For touchscreen or pen verification, draw, clear, redraw and confirm on the paired kiosk, then end the session and verify welcome. For the printer drill, prepare a Chinese handover report with at least 44 fictional checks in a disposable seeded run. For example, reopen **三日香灯供养**, move its accepted checks into **端午节当日补收**, then add the two matching checks from Demo 2. Confirm that the PDF has multiple pages before printing on A4. Compare the batch code, revision and totals to the app. Check repeated headers, page numbers, legibility, clipping and space to sign. Sign with a fictional mark and follow the physical handover step from Demo 2. Open staff links over HTTPS with the demo CA trusted.

For a VM rehearsal, verify that the kiosk browser starts after reboot and that the workstation reconnects. From Windows Veyon Master, verify one-way, key-authenticated access and denial from an unauthorized client. Rehearse returning from the mock and disconnect remote control before the visitor signs. The [Known limitations](KNOWN_LIMITATIONS.md#kiosk-and-device-verification) page records these physical checks as unverified. Record the build SHA, device, OS/browser versions, steps, expected and actual results, and any recovery or denial observed.

For the off-network check, disable Wi-Fi on a phone with mobile data or use a device on a separate unapproved network. Attempt the same member link and the two staff links from the launcher, then reconnect to the approved network and repeat. Record which endpoints timed out or refused the connection and which opened on the approved network. A certificate error alone still means the listener was reachable. Keep the addresses in the private rehearsal record.

For accessibility, rehearse with the kiosk screen reader and keyboard at 200% browser zoom in both languages. Start on the welcome screen and advance through registration, correction and agreement review. Check that page position and text are announced, focus moves to each rendered page, the keyboard reaches the acknowledgment after the final page, and controls stay visible when focused. Check that the signing assistance instructions are discoverable. Repeat the keyboard and zoom checks in the employee and collector workspaces and the member form, including errors and recovery. Record the assistive technology and browser versions and the first step that blocks completion.

## Owner feedback walkthrough

1. Invite the temple owner or delegate, an employee, a visitor or member stand-in, a collector and a general secretary representative. One person can cover multiple roles with separate browser profiles. Pick the exact build, prepare the fictional fixtures, and assign someone to take notes.
2. Run both timed demos. Have the participants operate their own interfaces and ask them where they had to stop, ask for help, repeat an entry or switch to paper. Record whether the demo response and handover instructions matched what they expected at each handoff. Mark any device drill you could not run as **Unverified**.
3. Review the [requirements discovery checklist](REQUIREMENTS_DISCOVERY.md) together. Write down accepted workflows, decisions still needed and changes requested. For each issue record the requirement ID or role, the step, the expected and observed behavior, its impact, the agreed next action, the responsible person and when it will be reviewed.
4. Keep a dated record with the build SHA and environment in temple-controlled storage. Review it with the owner, then record whether they accepted the fictional-data rehearsal, requested a rerun, or deferred a decision. Update the [acceptance matrix](project/ACCEPTANCE_CRITERIA.md) only when a check has a recorded outcome. Share summaries using fictional examples and omit credentials, grant links, real identities and financial data.

## Rehearsal with coding tools closed

1. Prepare two disposable [standalone Windows packages](INDEPENDENT_DEPLOYMENT.md) with fictional records. Write down their build SHA, start and stop commands, port bases and approved interface links before closing tools. Stop both packages.
2. Save any coding work and exit Claude, Codex and T3 normally. Leave WSL and unrelated services alone. Start each package from an ordinary PowerShell window in its own folder, using its recorded port base. Verify both apps' `/up` and `/login` pages over HTTPS.
3. Pair the kiosk in a separate browser profile, start and end an employee session, and confirm the visitor returns to welcome. In Check Collect, open the member location page and find a seeded check in the collector workspace. Restart the same installation and confirm the sample check and kiosk pairing persist.
4. Stop the disposable demo with its documented stop command. Record the build SHA, which tools were closed, whether the actions and restart succeeded, and any dependency you had to start. Mark the owner rehearsal **Unverified** until someone runs it with those tools closed.

## Reset and troubleshooting

After an interrupted Service Desk render or signing request, an operator can remove unreferenced agreement files and temporary render HTML whose last modification was at least 24 hours ago. The purge preserves in-flight publications, reviewed and signed agreements, and the signatures and certificates linked to them. The command reports a file count and can be rerun safely. Run it on demand using the database and private storage of the same Service Desk instance.

For the Windows demo, run from the repository root. If you installed with a custom `-DataRoot`, pass that same root to `Get-TdsPaths`.

```powershell
Import-Module .\tools\windows\lib\TdsDemo.psm1 -Force -DisableNameChecking
$paths = Get-TdsPaths
$data = Assert-TdsDataDirectory $paths 'service-desk'
$source = Get-TdsAppPath $paths 'service-desk'
Invoke-TdsNative $paths.Php @('artisan', 'tds:purge-agreement-artifacts', '--no-ansi') (Get-TdsAppEnvironment $paths $data) $source
```

For a persistent WSL checkout with the instance configured in the app’s `.env`, run `php artisan tds:purge-agreement-artifacts` from `apps/service-desk`.

On the Windows demo host, reset only the fictional demo root. Reset stops both apps, recreates the SQLite database and private storage of the selected app or apps, and reruns their seeders. Start again and refresh the launcher. Pair the Service Desk kiosk again after a Service Desk reset.

```powershell
.\tools\windows\Reset-DemoData.ps1
.\tools\windows\Start-Demo.ps1
```

Use `-App service-desk` or `-App check-collect` on reset to rebuild one app’s data. Reuse your custom `-DataRoot` and start options if applicable. On WSL, stop with Ctrl+C and rerun [`tools/dev/dev.sh --demo`](DEVELOPMENT.md#run-a-loopback-rehearsal) for freshly seeded data. Keep any fictional exports you need for evidence in private storage before resetting.

| Symptom | Recovery |
| --- | --- |
| Phone QR leads to loopback or times out | Check that the phone is on approved demo Wi-Fi. Use the Wi-Fi member link or regenerate the launcher with a valid `-MemberOrigin`. Check adapter addresses and the scoped firewall setup. |
| Staff or kiosk certificate error | Trust the demo CA on the intended operator account or kiosk, then reopen the printed HTTPS link. |
| Kiosk offline or pairing code expired | Keep the kiosk visible. Check its origin and connection, then have the Service Desk administrator issue a new code for the selected workstation if needed. |
| Kiosk returns from a reload to an external-form prompt | The launch was already used. The employee can present the next screen or present the mock again. For a full-page mock, return to the original kiosk link using the paired browser. Where provisioned, use Veyon Master **Start application** (启动应用程序) → `kiosk-return`. |
| Photo fails or receipt is missing | Retry the failed upload or original submission in the same browser. Use JPG for unsupported formats. If uncertain, ask the collector to check the registration before starting another. |
| No check eligible for the batch | Check that the registration was accepted, uses the same collection location, and is available to add. Manage moves from the check’s current open batch. |
| PDF or report generation fails | Verify the Windows Chrome installation or the WSL Chrome binary and pinned CJK fonts. Check the app’s diagnostic error code and retry after restoring the prerequisite. |
| Secretary cannot see the batch | Refresh after the collector records physical handover for the signed revision. Check the role, filters, and batch code. |
