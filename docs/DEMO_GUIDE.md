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
| 6:00–8:00 | Choose **生成协议** (Prepare agreement) and **向访客展示协议** (Show agreement to visitor). End Veyon remote control. The visitor scrolls to the bottom of the last page, chooses **我已阅读协议** (I have read the agreement), checks **我同意签署** (I agree to sign), draws a fictional mark, and chooses **确认签名** (Confirm signature). If rehearsing redraw, clear the first mark before confirming. | The kiosk displays **协议已签署** (Agreement signed). In the console open **已签 PDF** (Signed PDF) and inspect the reviewed pages and appended certificate page. |
| 8:00–9:00 | Choose **完成登记** (Complete registration), then **结束会话** (End session) and confirm. Reload the kiosk while it is on welcome. Open **会话历史** (Session history) on the employee side. | Welcome remains clean after reload. The authorized staff history contains the session and its PDFs. |

### Configured ChMeetings view

Before the demo, set the owner-approved live form URL in the ignored Service Desk `.env` as `TDS_CHMEETINGS_URL`. Set `TDS_KIOSK_FRAME_ORIGINS` in the launcher shell to include the exact HTTPS origin of that form and restart. Sign in as the Service Desk administrator and open **外部表单** (External forms). If the configured ChMeetings entry is disabled, edit it, set it to **已启用** (Active), and choose **保存设置** (Save settings). Recheck activation after a demo reset.

At the start of Demo 1, open the configured entry through **在访客屏打开表单** (Open form on visitor kiosk) and show **演示用途：请勿提交** (Demo only. Do not submit.). Keep the live form view-only. Leave its fields untouched. Ask the visitor to use **请求返回服务台** (Request return to Service Desk), then present the mock to demonstrate completion. If the live iframe fails to load, return to Service Desk and continue with the mock. See the [Windows configuration](../tools/windows/README.md) and [WSL configuration](../tools/dev/README.md).

## DEMO-2 · Check Collect

Allow about **10 minutes** for matching and handover and **4 extra minutes** for phone submissions. Sign in as the collector and secretary in separate browser profiles. Have fictional paper checks, a printer or prepared paper prop, and the public collection QR at hand.

Before presenting, look in **支票审核** (Check review) and **批次** (Batches) to confirm which fixtures your build seeds. The full DEMO-2 fixture set calls for about 100 fictional checks. Select examples of duplicate numbers, wrong amounts, missing or unclear photos, digital registrations without paper, paper without a registration, corrections, replacements, returns, custom purposes, multiple same-day batches, a multi-day batch with a custom heading, and prepared and submitted reports. Find rows by the visible status, date, or search filters. Use the check or batch reference displayed by the current run.

If the lists start empty, submit a fictional check through the member link and use collector **快速登记** (Quick entry) for a paper-only example. Use the collection location shown by the launcher. Add the two checks to the demonstration as you verify them. The repository can generate a matching front and back to print, photograph, or upload. In a prepared WSL checkout run:

```bash
export PATH="$HOME/.config/herd-lite/bin:$PATH"
(cd apps/check-collect && php artisan tds:member-check-fixtures)
```

The command writes `front.jpg` and `back.jpg` under ignored `artifacts/phase-b/cc-member/fixtures/`. Both sides have the fictional overprint and zeroed MICR. Copy them to the demo device privately or print the pair. For a second check with independent data, prepare another visibly marked fictional prop with a zeroed MICR line and a different check number or date.

| Elapsed | Collector and secretary actions | Expected result |
| --- | --- | --- |
| 0:00–2:00 | Open **支票审核** (Check review). Sort by check number or search by the member’s registration reference. Compare names, number, date, amount, and photos to the sample paper. Use **标记已收到** (Mark received), then **确认核对无误** (Mark verified) and **审核通过** (Accept) on a matching record. Show **记录差异** (Record discrepancy) on a separate example if available. | Receipt, verification, and digital status appear separately. Only eligible accepted checks are available to batch. |
| 2:00–4:00 | Open **批次** (Batches), choose **新建批次** (Create batch), select the same collection location, and enter a distinctive title and **印刷报表标题** (Printed report heading), such as `端午节敬仪专用收费表`. Select and **添加支票** (Add check). If rehearsing a move, use two open batches at the same location. | **收集中** (Open) shows the accepted checks, count, total and date range. The secretary cannot see the batch yet. |
| 4:00–6:00 | Choose **生成移交报表** (Prepare handover report). Open **打印视图** (Print view) or **下载 PDF** (Download PDF) and print. Verify batch code, printed heading, revision, count and total, then sign the collector line with a fictional mark. | The batch is **待移交** (Prepared for handover). The report version on the paper matches the prepared revision. |
| 6:00–8:00 | Physically pass the sample checks and signed report to the person playing the secretary. Under **记录实物移交** (Record physical handover), select the revision on the signed paper, tick the acknowledgment, and choose **确认移交** (Confirm handover). | The collector sees **已移交总秘书处** (Submitted), with the handover recorded for that revision. |
| 8:00–10:00 | Refresh **总秘书处** (General secretary), find the batch by title or code, and open it. Inspect a check row. Choose **下载 PDF** (Download PDF), **下载 XLSX** (Download XLSX), and **下载归档 ZIP** (Download archive ZIP). | PDF and XLSX totals agree with the batch. The XLSX keeps leading zeros. The authorized archive includes the report, structured records, and available evidence and images. |

For a revision drill, reopen the prepared batch with a reason before the simulated handover. Prepare it again, print and sign the new version, and confirm handover with that version. The former revision is marked **已失效** (Invalidated). For a screen-only rehearsal without paper, stop at **待移交** (Prepared for handover) and open an existing submitted fixture on the secretary side, if one is available.

## Physical device rehearsal

Use a few phones on the approved demo Wi-Fi. Scan the launcher’s member QR and confirm it opens the correct collection location. In iPhone Safari and Android Chrome, photograph each side with the native picker, wait for upload, review, draw a fictional mark, and submit. Read the instruction to place the sample original in the box. Give the registration reference to the collector, who searches for it and compares the two files to the paper. On Android, repeat an upload after interrupting the connection. On iPhone, if the picker returns an unsupported file, retry with a new photo or JPEG. Test each phone’s upload and receipt independently.

For touchscreen or pen verification, draw, clear, redraw and confirm on the paired kiosk, then end the session and verify welcome. On the physical printer, print a multi-page Chinese batch, compare its revision and totals to the app, and check repeated headers, legibility and space to sign. From a separate device outside the approved network, verify that the demo listeners cannot be reached. Open a staff link only over HTTPS with the demo CA trusted.

For a VM rehearsal, verify that the kiosk browser starts after reboot and that the workstation reconnects. From Windows Veyon Master, verify one-way, key-authenticated access and denial from an unauthorized client. Rehearse returning from the mock and disconnect remote control before the visitor signs. The [Known limitations](KNOWN_LIMITATIONS.md#kiosk-and-device-verification) page records these physical checks as unverified. Record the build SHA, device, OS/browser versions, steps, expected and actual results, and any recovery or denial observed.

## Reset and troubleshooting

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

Review sample forms, purposes, acknowledgment and photo handling, paper custody, report formats, access, hosting, and retention with the temple after the walkthrough. Record the answers in the [requirements discovery checklist](REQUIREMENTS_DISCOVERY.md).
