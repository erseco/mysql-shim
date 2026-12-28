# Portable PHP and mysqlnd on integrated main

**Review snapshot, 28 December 2026.** Prefer portable PHP and the #46 cursor.
The first ten matched Chromium rounds per application show no clear overall
advantage for mysqlnd. Its paired workflow savings relative to P1 were
−0.27% on Moodle, −0.06% on Omeka S and +0.36% on FacturaScripts. Each
is smaller than the corresponding MAD. #41 reduced the cost of expression
handling on FacturaScripts. Its 2.84% paired workflow saving in this sample
still has an interval crossing zero. Keep the SQL, export and browser findings
separate. No production code is changed here.

The first sample contains 120 complete workflows and 360 warm requests.
A fixed extension to 32 rounds per application is in progress to check those
intervals and balance the four positions. The separate full Moodle installer
and cross-browser matrix will be added to this draft. The following tables
use only the completed, checked observations.

## What ran

| Arm | Input and scope |
| --- | --- |
| P0 | Historical #33 `73d2a2a7efa98d8f76dd4db5e19f504fc6d160c1`. SQL reference only, with known differences. |
| P1 | Main `902aa59a26a3710e4543a1f526c065096b1c4811`. Includes #51, #49, #46 and #50. |
| P2 | #41 `ff83398f51899b89e8f61921eb22b3af2a19a86d` on P1. Only `src/Expressions.php` and its tests differ. |
| M1, M2 | P1, P2 with the isolated #38 plugin and session `d7ff8c281e720ca23b8832a15a1ec027fd0e347c` built for JSPI at #42 `a105b334103f286edee524b2c45f7c340082c470`. Use mysqli on Moodle and FacturaScripts, PDO MySQL on Omeka. |
| H1, M3 | Export controls only. H1 uses #44 `78478f9f29af769af458deb4254a974ed02e0e92` with its private patch. M3 uses that binary with P1 and the [delegating session](delegate-cursor.patch). |

The main Chromium matrix was staged from clean P1 and P2 checkouts.
During integration we used #46 `34b76f978ca19aefd9915d3cf1c89f5c64998d33`
and applied the two-file diff from `5206cc70f68469a26dfb3e27e752ac932615236f` to
`a120913ec9a9e67216e28ea07350f9afc2293932` for P2. The secondary workflows,
profiles, Safari and cursor checks keep those original identifiers. After the
merges and #41 refresh, `diff -qr` on both rebuilt distributions found zero
differences. Installed PHP hashes, also checked inside the hosts, were
`764605c79bb925490e9539ded8b635a378973a7c3e63151ae4a9c9e22bd04b04`
and `2176109c46f4d294e1de0610368cffe11461e540c55d10d4d57f443c0d32039d`.
The mysqlnd arms use the corresponding PHP files verbatim. No accelerator was loaded.

* Apple M5, ten cores, 24 GiB, arm64, macOS 26.4, Apple clang 21.
  [Host commits, application releases and tool versions](COMPARISON.md#software)
  are unchanged. Chromium 161.0.8219.4, Playwright 1.66.1, Node 26.15.1.
  CLI PHP 8.4.29 / SQLite 3.55.0 and WASM PHP 8.3.37 / SQLite 3.51.0
  reported eight-byte integers. The [module recipe](https://github.com/erseco/mysql-shim/tree/a105b334103f286edee524b2c45f7c340082c470/tests/native/mysqlnd-wasm)
  uses Emscripten 4.0.19, `-O2` and `wasm-opt -Oz`.
* One active timing task per machine, exclusive advisory file lock. The
  [load log](results/controlled/load.csv) records sampled CPU use, 100% per
  core. We retained the [five-round SQL pilot](results/controlled/pilot.csv)
  but excluded it in full after competing work reached 619.8% total CPU.
  Prior [workflow observations](results/controlled/superseded.csv) used an
  earlier #46 build and also stay out of the comparison.
* For subsequent paired runs, sample every ten seconds and at both ends.
  Wait to start below 300% total, 80% virtualization and 40% other test
  processes. Reject the entire block for a concurrent build, a five-second
  wall/monotonic discrepancy, other test processes at 120%, outside CPU
  at 500% or two successive samples at 300% outside. A failed operation
  stays a failure. The earlier export series recorded total load only.
* Positive percentages mean less elapsed time. Subtract each candidate
  time from the corresponding control, divide by that control and take
  the median. MAD is the median absolute distance to the median. For ten
  pairs, observations two and nine in sorted order give a 97.85% sign
  interval for the median under independent sampling. Treat the interval
  as descriptive on this one machine. No claim when scatter exceeds the
  effect. Only the 30 warm observations support the reported nearest-rank
  p95. Use one median per cold context for paired warm comparisons.

## Chromium workflows

[Raw samples](results/integrated/timing.jsonl) cover ten starts per arm
and host. Each block uses one fresh context for the authenticated request
probe and another for the business workflow, both with persistence and
reopening. The clock runs from just before boot through the final application
assertion. [Test boundaries](README.md#initial-pilot-protocol) describe
the gradebook, multilingual items and posted sales invoice. The readiness
checks include polling. Dashboard means elapsed from cold boot. Warm is an
uncached authenticated GET. Do not add these overlapping or separate clocks.
Moodle restores the normal snapshot here. All times are ms.

The host recorded the PHP hash, client extensions, backend counters and
database settings. A mismatched driver or zero bridge calls invalidates
the sample. Per warm request the original clients made 32 calls on Moodle,
9 on Omeka S and 21 on FacturaScripts in the first block. The ordinary PHP
controls carry no client module. The [staged payloads](results/controlled/sizes-chromium.jsonl)
use the zstd bundle and per-file gzip at level 9 for the worker and requested
runtime resources, excluding the common shell and ICU. HTTP bytes count local
requests and differ from the cold compressed payload. PHP peak is the highest
sampled request peak. WASM is the highest observed linear heap size.

Separate [Moodle](results/controlled/steps-m53.csv),
[Omeka](results/controlled/steps-om.csv) and [FacturaScripts](results/controlled/steps-fs.csv)
files record ten pairs per arm for quiz and file checks, uploads, resource
templates, multilingual queries, purchase invoices, full credit and MultiCompany.
Those clocks have their own fixtures and never enter workflow totals.

| Playground | Arm | To dashboard | Warm | Warm p95 | Write | Read | Complex | Workflow | p95 | MAD |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Moodle 5.3 | P1 | 5783.6 | 236.3 | 537.2 | 120.1 | 64.3 | 386.0 | 13650.5 | — | 331.0 |
| Moodle 5.3 | P2 | 5786.5 | 241.3 | 540.1 | 191.7 | 62.2 | 385.5 | 14344.5 | — | 560.4 |
| Moodle 5.3 | M1 | 6781.7 | 230.2 | 543.1 | 216.9 | 61.5 | 386.1 | 14026.5 | — | 594.0 |
| Moodle 5.3 | M2 | 6766.7 | 181.9 | 536.7 | 172.5 | 66.5 | 385.9 | 13831.7 | — | 706.3 |
| Omeka S | P1 | 2714.9 | 58.1 | 79.1 | 839.6 | 37.5 | 101.1 | 8511.7 | — | 140.8 |
| Omeka S | P2 | 2637.7 | 57.9 | 78.6 | 589.4 | 37.7 | 102.4 | 8425.5 | — | 54.2 |
| Omeka S | M1 | 2935.3 | 37.8 | 226.4 | 839.2 | 38.7 | 101.9 | 8476.7 | — | 85.9 |
| Omeka S | M2 | 2648.5 | 38.7 | 80.7 | 835.3 | 37.5 | 103.5 | 8402.6 | — | 60.2 |
| FacturaScripts | P1 | 3459.9 | 21.6 | 22.5 | 300.7 | 12.0 | 191.9 | 8622.7 | — | 42.5 |
| FacturaScripts | P2 | 3085.4 | 21.5 | 26.5 | 302.4 | 12.3 | 191.1 | 8432.1 | — | 184.2 |
| FacturaScripts | M1 | 3457.6 | 21.9 | 23.1 | 305.1 | 13.5 | 193.0 | 8599.4 | — | 60.7 |
| FacturaScripts | M2 | 3283.9 | 22.2 | 23.8 | 304.0 | 13.6 | 191.1 | 8277.1 | — | 105.1 |

| Playground | Comparison | Saved ms | Saved % | MAD pp | Faster/slower | Median interval % |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| Moodle 5.3 | P2 vs P1 | -57.7 | -0.42 | 7.81 | 3/7 | -11.76 to +7.80 |
| Moodle 5.3 | M1 vs P1 | -40.5 | -0.27 | 4.86 | 5/5 | -10.18 to +6.03 |
| Moodle 5.3 | M2 vs P1 | -283.3 | -2.09 | 8.07 | 5/5 | -10.81 to +10.17 |
| Moodle 5.3 | M2 vs P2 | +288.9 | +2.14 | 3.57 | 7/3 | -6.88 to +5.92 |
| Moodle 5.3 | M2 vs M1 | -21.0 | -0.17 | 5.84 | 5/5 | -7.93 to +7.26 |
| Omeka S | P2 vs P1 | +28.0 | +0.32 | 1.13 | 6/4 | -7.24 to +4.48 |
| Omeka S | M1 vs P1 | -5.5 | -0.06 | 2.32 | 5/5 | -1.74 to +8.20 |
| Omeka S | M2 vs P1 | +37.7 | +0.45 | 1.47 | 7/3 | -1.71 to +9.53 |
| Omeka S | M2 vs P2 | +48.5 | +0.58 | 1.41 | 6/4 | -1.80 to +8.92 |
| Omeka S | M2 vs M1 | +116.9 | +1.38 | 2.95 | 6/4 | -2.77 to +4.01 |
| FacturaScripts | P2 vs P1 | +246.8 | +2.84 | 1.49 | 7/3 | -0.27 to +4.51 |
| FacturaScripts | M1 vs P1 | +30.9 | +0.36 | 1.19 | 6/4 | -1.52 to +2.23 |
| FacturaScripts | M2 vs P1 | +358.4 | +4.17 | 1.14 | 8/2 | -1.20 to +5.48 |
| FacturaScripts | M2 vs P2 | +52.3 | +0.63 | 1.90 | 6/4 | -4.06 to +5.25 |
| FacturaScripts | M2 vs M1 | +311.0 | +3.62 | 1.63 | 8/2 | -0.07 to +5.56 |

| Playground | Arm | Runtime | Install or snapshot | Login | To dashboard | Reopen | First GET | PHP MiB | WASM MiB | Payload bytes |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Moodle 5.3 | P1 | 1171.1 | 30.5 | 201.0 | 5783.6 | 4725.7 | 201.9 | 40.87 | 267.6 | 66,628,028 |
| Moodle 5.3 | P2 | 1227.2 | 30.0 | 173.0 | 5786.5 | 4723.4 | 192.3 | 40.87 | 267.6 | 66,629,918 |
| Moodle 5.3 | M1 | 1205.4 | 27.0 | 181.5 | 6781.7 | 4712.9 | 212.1 | 43.90 | 242.8 | 66,719,028 |
| Moodle 5.3 | M2 | 1171.4 | 29.0 | 191.5 | 6766.7 | 4714.3 | 246.0 | 43.90 | 237.9 | 66,720,918 |
| Omeka S | P1 | 1279.8 | 544.9 | 128.1 | 2714.9 | 1863.7 | 77.0 | 15.75 | 117.0 | 19,305,991 |
| Omeka S | P2 | 1199.7 | 545.3 | 129.6 | 2637.7 | 1865.1 | 78.0 | 15.87 | 117.0 | 19,304,718 |
| Omeka S | M1 | 1273.1 | 515.2 | 129.3 | 2935.3 | 1858.1 | 77.4 | 17.26 | 119.4 | 19,374,292 |
| Omeka S | M2 | 1249.0 | 515.6 | 128.8 | 2648.5 | 1863.6 | 77.3 | 16.60 | 119.4 | 19,373,019 |
| FacturaScripts | P1 | 59.8 | 2506.9 | 148.6 | 3459.9 | 845.8 | 22.3 | 14.85 | 76.8 | 12,816,440 |
| FacturaScripts | P2 | 63.4 | 2389.4 | 172.3 | 3085.4 | 835.4 | 22.1 | 14.85 | 76.8 | 12,803,857 |
| FacturaScripts | M1 | 65.6 | 2469.8 | 150.1 | 3457.6 | 839.6 | 22.6 | 15.37 | 92.2 | 12,907,050 |
| FacturaScripts | M2 | 64.9 | 2418.6 | 142.4 | 3283.9 | 831.4 | 23.3 | 15.37 | 92.2 | 12,894,467 |

| Playground | Arm | WASM fetch | Extract | Boot | SQLite MiB | Reopened MiB | HTTP bytes |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Moodle 5.3 | P1 | 22.45 | 1374.05 | 5773.99 | 9.67 | 9.67 | 118360299 |
| Moodle 5.3 | P2 | 22.20 | 1367.05 | 5778.27 | 9.67 | 9.67 | 118362189 |
| Moodle 5.3 | M1 | 22.55 | 1372.10 | 6772.28 | 9.67 | 9.67 | 118640516 |
| Moodle 5.3 | M2 | 23.55 | 1395.95 | 6755.48 | 9.67 | 9.67 | 118642406 |
| Omeka S | P1 | 40.65 | 201.90 | 2513.33 | 0.73 | 0.73 | 68706144 |
| Omeka S | P2 | 40.20 | 201.85 | 2433.62 | 0.73 | 0.73 | 68704871 |
| Omeka S | M1 | 38.00 | 202.65 | 2732.50 | 0.73 | 0.73 | 68884039 |
| Omeka S | M2 | 39.70 | 204.40 | 2450.37 | 0.73 | 0.73 | 68882766 |
| FacturaScripts | P1 | 23.85 | 62.50 | 3367.00 | 2.66 | 2.66 | 27077847 |
| FacturaScripts | P2 | 26.75 | 62.20 | 2997.60 | 2.66 | 2.66 | 27065264 |
| FacturaScripts | M1 | 25.35 | 62.70 | 3366.31 | 2.66 | 2.66 | 27350172 |
| FacturaScripts | M2 | 25.20 | 61.95 | 3194.33 | 2.66 | 2.66 | 27337589 |


## SQL replay

[Session observations](results/controlled/sql.csv) sum the query timers for
each replay, including the relevant adapter and consumption. Setup and
connection times have separate columns. Each entry below is a median of
ten complete sessions in ms. P0 fails strict equivalence. The four integrated
arms agree. The controls replay the same SQL after binding, but do not boot
a browser. Keep native and Node results separate.

| Runtime | Capture | P0* | P1 | P2 | M1 | M2 | P1 / P2 / M1 / M2 PHP peak MiB |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: |
| CLI | Moodle 5.3 | 3,103.4 | 3,195.0 | 3,289.3 | 3,037.6 | 2,965.2 | 16.05 / 16.05 / 16.05 / 16.05 |
| CLI | Omeka S | 895.8 | 908.3 | 910.5 | 891.0 | 888.9 | 4.18 / 4.18 / 4.18 / 4.18 |
| CLI | FacturaScripts | 1,090.9 | 1,104.0 | 1,067.6 | 1,110.9 | 1,054.7 | 5.69 / 5.69 / 5.65 / 5.66 |
| CLI | Moodle 4.5 | 3,463.9 | 3,576.3 | 3,475.1 | 3,264.7 | 3,481.5 | 16.85 / 16.85 / 16.85 / 16.85 |
| Node | Moodle 5.3 | 6,028.0 | 6,470.8 | 6,416.6 | 6,003.6 | 5,981.2 | 16.81 / 16.81 / 16.84 / 16.84 |
| Node | Omeka S | 490.1 | 538.3 | 521.2 | 475.1 | 506.4 | 8.94 / 8.95 / 9.01 / 9.02 |
| Node | FacturaScripts | 1,606.6 | 1,644.4 | 1,583.3 | 1,747.7 | 1,544.1 | 9.00 / 9.00 / 9.05 / 9.05 |
| Node | Moodle 4.5 | 6,681.6 | 6,677.0 | 6,769.2 | 6,343.7 | 6,382.0 | 17.16 / 17.16 / 17.19 / 17.19 |

<details>
<summary>Paired SQL savings and spread, ten pairs per row</summary>

| Runtime | Capture | Comparison | Saved ms | Saved % | MAD pp | Faster/slower | Median interval % |
| --- | --- | --- | ---: | ---: | ---: | ---: | ---: |
| CLI | Moodle 5.3 | P2 vs P1 | -35.4 | -1.12 | 1.69 | 4/6 | -3.54 to +3.01 |
| CLI | Moodle 5.3 | M1 vs P1 | +173.9 | +5.50 | 2.87 | 9/1 | +1.37 to +10.76 |
| CLI | Moodle 5.3 | M2 vs P1 | +268.7 | +8.13 | 1.43 | 10/0 | +5.25 to +12.75 |
| CLI | Moodle 5.3 | M2 vs P2 | +252.2 | +7.99 | 3.36 | 10/0 | +5.19 to +14.95 |
| CLI | Moodle 5.3 | M2 vs M1 | +54.8 | +1.82 | 1.55 | 7/3 | -1.07 to +7.52 |
| CLI | Omeka S | P2 vs P1 | -4.4 | -0.48 | 0.52 | 1/9 | -4.46 to -0.08 |
| CLI | Omeka S | M1 vs P1 | +13.7 | +1.51 | 0.80 | 9/1 | +0.68 to +3.46 |
| CLI | Omeka S | M2 vs P1 | +12.3 | +1.37 | 2.13 | 6/4 | -19.71 to +3.95 |
| CLI | Omeka S | M2 vs P2 | +18.6 | +2.05 | 1.31 | 8/2 | -18.34 to +3.69 |
| CLI | Omeka S | M2 vs M1 | +0.2 | +0.02 | 0.92 | 5/5 | -14.11 to +0.77 |
| CLI | FacturaScripts | P2 vs P1 | +42.1 | +3.76 | 2.88 | 7/3 | -0.75 to +8.09 |
| CLI | FacturaScripts | M1 vs P1 | -5.5 | -0.50 | 1.14 | 3/7 | -4.94 to +3.03 |
| CLI | FacturaScripts | M2 vs P1 | +43.3 | +3.95 | 0.99 | 8/2 | -8.92 to +5.05 |
| CLI | FacturaScripts | M2 vs P2 | -3.9 | -0.37 | 2.17 | 4/6 | -12.87 to +3.80 |
| CLI | FacturaScripts | M2 vs M1 | +51.0 | +4.62 | 0.87 | 9/1 | +3.12 to +5.86 |
| CLI | Moodle 4.5 | P2 vs P1 | +16.6 | +0.47 | 2.34 | 7/3 | -3.17 to +7.11 |
| CLI | Moodle 4.5 | M1 vs P1 | +234.4 | +6.70 | 2.39 | 10/0 | +5.48 to +15.68 |
| CLI | Moodle 4.5 | M2 vs P1 | +170.4 | +4.82 | 6.68 | 7/3 | -2.42 to +16.61 |
| CLI | Moodle 4.5 | M2 vs P2 | +144.4 | +3.94 | 2.68 | 7/3 | -2.79 to +6.71 |
| CLI | Moodle 4.5 | M2 vs M1 | -117.1 | -3.56 | 2.59 | 1/9 | -9.62 to -1.00 |
| Node | Moodle 5.3 | P2 vs P1 | +17.7 | +0.29 | 2.99 | 5/5 | -3.90 to +6.50 |
| Node | Moodle 5.3 | M1 vs P1 | +442.6 | +7.28 | 2.69 | 9/1 | +5.02 to +13.25 |
| Node | Moodle 5.3 | M2 vs P1 | +415.7 | +6.59 | 2.74 | 10/0 | +4.64 to +11.65 |
| Node | Moodle 5.3 | M2 vs P2 | +386.6 | +6.39 | 1.52 | 10/0 | +4.25 to +8.23 |
| Node | Moodle 5.3 | M2 vs M1 | -54.1 | -0.91 | 1.57 | 3/7 | -3.97 to +4.13 |
| Node | Omeka S | P2 vs P1 | +8.4 | +1.43 | 3.71 | 6/4 | -3.98 to +11.51 |
| Node | Omeka S | M1 vs P1 | +49.9 | +10.27 | 5.47 | 9/1 | +0.22 to +22.08 |
| Node | Omeka S | M2 vs P1 | +43.6 | +9.02 | 5.90 | 9/1 | +1.71 to +23.42 |
| Node | Omeka S | M2 vs P2 | +35.9 | +6.90 | 2.55 | 9/1 | +3.62 to +14.49 |
| Node | Omeka S | M2 vs M1 | -9.6 | -2.19 | 2.92 | 3/7 | -6.40 to +4.34 |
| Node | FacturaScripts | P2 vs P1 | +109.6 | +7.01 | 2.31 | 8/2 | -2.71 to +9.53 |
| Node | FacturaScripts | M1 vs P1 | -70.3 | -4.48 | 3.04 | 1/9 | -14.33 to -1.01 |
| Node | FacturaScripts | M2 vs P1 | +125.8 | +7.32 | 2.88 | 9/1 | +4.01 to +12.23 |
| Node | FacturaScripts | M2 vs P2 | +2.0 | +0.12 | 1.75 | 6/4 | -2.02 to +8.25 |
| Node | FacturaScripts | M2 vs M1 | +147.0 | +8.96 | 3.63 | 9/1 | +4.12 to +20.67 |
| Node | Moodle 4.5 | P2 vs P1 | -37.2 | -0.59 | 1.61 | 3/7 | -4.68 to +6.30 |
| Node | Moodle 4.5 | M1 vs P1 | +323.7 | +5.12 | 4.16 | 8/2 | -2.12 to +12.01 |
| Node | Moodle 4.5 | M2 vs P1 | +412.3 | +6.51 | 4.23 | 7/3 | -1.35 to +12.57 |
| Node | Moodle 4.5 | M2 vs P2 | +444.6 | +7.00 | 1.15 | 9/1 | +3.01 to +8.51 |
| Node | Moodle 4.5 | M2 vs M1 | +73.8 | +1.20 | 1.55 | 7/3 | -1.47 to +3.92 |

</details>

### Where #41 helps

#41 lets a literal followed immediately by a comma or closing parenthesis
go straight to `primary()`. It still uses the original value conversion.
[Five paired profiles](results/controlled/profiles.csv) of the engine, measured
apart from release runs, sum the exclusive expression, tokenization and
balancing timers. [Counts](results/controlled/details.csv) use another copy
with detailed instrumentation. These percentages describe SQL time,
excluding host code. Absolute phase medians in ms follow P1 → P2.

| Capture | Fast path / visits | CLI ms | Node ms | P1 time share CLI / Node |
| --- | ---: | ---: | ---: | ---: |
| Moodle 5.3 | 1,020 / 9,013 | 139.67 → 139.40 | 296.82 → 299.91 | 4.75% / 5.05% |
| Moodle 4.5 | 1,069 / 9,602 | 150.83 → 150.92 | 313.15 → 313.81 | 4.71% / 5.15% |
| Omeka S | 248 / 296 | 9.90 → 9.39 | 11.39 → 10.77 | 1.09% / 2.30% |
| FacturaScripts | 57,241 / 58,802 | 151.13 → 99.89 | 353.16 → 240.74 | 13.41% / 21.10% |

The literal share in this invoice trace is 97.35%. The older 78% used a
different workload. FacturaScripts spent 33.90% / 31.70% less on the phase
in five of five pairs in each runtime. Multiplying share by phase savings
predicts roughly 4.5% / 6.7% less **instrumented engine** time, assuming the
rest stays fixed. The same code also runs before non-literals. Moodle 5.3
spent 1.50% more on this phase in Node, or about 0.08% of profiled SQL.
Omeka's high literal share describes very few calls.

In the [transactional control](results/controlled/micro.csv) ten paired
medians of 500 samples each gave 92.76 → 86.76 μs CLI and 210.63 → 199.94 μs
Node per literal INSERT. Paired savings were 6.31% and 5.15% with ten wins
in each runtime. The nested INSERT still has some simple arguments. It saved
2.63% / 2.09%. Indexed reads were inconclusive. Setup and the first
transaction warm the fixture. The timings include no verification pass.

### Correctness

* **PASS** for [ordered response and final-table parity](results/controlled/parity.json)
  across P1, P2, M1 and M2 in both runtimes. 100,096 positions from 186 requests
  plus 21,836 purchase and reversal statements from 63 requests. Keep the 11
  expected missing-table probes. **FAIL** for P0 parity. It differs in Moodle
  and FacturaScripts metadata and in the translator's stored column metadata.
  Its Omeka insert IDs also predate #49. P0 times are historical context only.
* [Field checks](results/controlled/insert-ids.json) independently found exactly
  118 client insert-ID differences in 1,088 statements for the pre-#49 control
  `5206cc7`. Zero remained after integration, including P2. All 41 tables
  agreed in both runtimes.
* **PASS at posting precision** for [sales, purchase and reversal](results/controlled/ledger.json).
  The browser checks retained the invoice and ledger after reload. Separate
  server controls covered 32,742 statements and 690 commits. Sale 92.28 + 15.26
  = 107.54, purchase 19.99 + 4.20 = 24.19, full credit −107.54. All four entries
  balanced. MySQL agreed on 24 probes and 15 reopened sets. MariaDB had two
  probe and two aggregate formatting differences such as `0.00` versus `0`.
  These controls establish neither identical formatting nor general DECIMAL parity.
* Local PHP 8.4.29 passed Composer validation, style and PHPStan. PHPUnit passed
  2,771 tests / 11,366 assertions on P1 and 2,774 / 11,387 on P2. We verified
  the hashes of the [independent server recordings](results/integrated/reference.json)
  before replay. Both passed 559/559 MariaDB and 37/37 date tests. **FAIL**
  for the extra MySQL suite, the same [12/557 mismatches](COMPARISON.md#sql-correctness)
  on each version, including both routes for each of six cases.

## Streaming and exports

**PASS for the portable cursor.** [The raw observations](results/controlled/exports.csv)
cover five shapes, nine modes, two runtimes, ten fresh processes and three reads per
process. [Ordered SHA-256](results/controlled/digests.json) matched across every mode,
including the integer ID check. The hot loop increments a hash of each serialized
row and retains no output. It includes hashing, so small differences in total
time do not measure the cost of fetching alone. The extra Zend peak is relative
to the reset after preparing the fixture. The process high-water mark includes
the interpreter and the in-memory SQLite database. Node also includes V8.

First read per process, 20,000 rows of 1,024 bytes each. Times in ms, peaks in
bytes, rate in thousands of rows per second. Cell order is **CLI / Node**.

| Reader | Extra Zend peak | First row | Last row | Total | Rate |
| --- | ---: | ---: | ---: | ---: | ---: |
| Buffered PHP | 30,471,552 / 30,463,344 | 4.867 / 11.436 | 64.08 / 108.79 | 64.87 / 110.36 | 308.3 / 181.2 |
| Direct PHP cursor | 7,224 / 7,096 | 0.033 / 0.129 | 62.78 / 112.11 | 62.79 / 112.16 | 318.6 / 178.3 |
| Translated PHP cursor | 21,984 / 21,688 | 0.191 / 0.859 | 62.11 / 110.50 | 62.12 / 110.53 | 321.9 / 180.9 |
| Generator | 7,832 / 7,560 | 0.035 / 0.269 | 63.55 / 111.83 | 63.57 / 111.99 | 314.7 / 178.6 |
| Batches of 64 | 103,544 / 103,240 | 0.059 / 0.345 | 63.40 / 110.85 | 63.41 / 111.00 | 315.5 / 180.2 |
| PDO SQLite | 6,176 / 6,080 | 0.005 / 0.026 | 61.75 / 105.51 | 61.76 / 105.53 | 323.9 / 189.5 |
| #44 buffered | 30,470,512 / 30,470,360 | 4.920 / 12.005 | 63.98 / 110.85 | 64.79 / 112.65 | 308.7 / 177.5 |
| #44 unbuffered | 23,856 / 23,616 | 0.046 / 0.536 | 63.57 / 116.28 | 63.58 / 116.47 | 314.6 / 171.7 |
| M3 delegate | 50,968 / 48,872 | 0.154 / 0.861 | 63.84 / 117.27 | 63.86 / 117.52 | 313.2 / 170.2 |

The [original #44 control](results/controlled/legacy.json) ran its two modes in
one process. We reproduced 30,471,720 and 23,384 bytes there. Use the independent
processes above for a fair comparison. The first run uses a different SQL fixture
constructor, session warm-up and consumer.

* At 1,000, 20,000 and 100,000 rows, direct PHP used the same incremental peak
  in each runtime. At 100,000 the CLI process peaked at 348 MiB buffered versus
  203 MiB streamed. Node linear memory started at 191 MiB after loading the
  fixture, reached 476 MiB buffered and stayed at 191 MiB streamed. Its process
  peaks were 541 and 394 MiB. No further median linear growth occurred by the
  third direct read. With 64 KiB fields the direct Zend peak rose to 141,264
  and 141,136 bytes. Row width matters. SQLite sorting, temporary results and
  output storage can still grow with the data.
* Timing used 1 GiB and OPcache off. Separately, setting PHP to 32 MiB
  allowed all seven streaming modes to read 100,000 rows from a file in
  CLI and twice from memory in Node. The buffered negative controls failed
  in `Result.php` at `fetchAll()`. Both reported a 64 MiB **hard** limit.
  Those failures contribute no elapsed-time samples.
* [Delegation](delegate-cursor.patch) uses the normal portable distribution.
  Relative to #44 it changes the session by +15/−23 PHP lines and drops the
  private Engine patch. It still needs the old plugin's unbuffered result
  lifecycle, +136/−19 C lines relative to #38, along with a 147-line session
  instead of 122. The scope remains simple unbuffered table reads. Prepared
  reads remain buffered. There is no reason to carry that layer for exports.

### EasyAdmin

The [writer](results/controlled/easyadmin.csv) is EasyAdmin 3.4.55's actual table
writer with a counting sink. It emits batches of 500, so a streamed export
retains more than the standalone cursor. The control is the portable DBAL driver
just before #46. We compared ten alternating pairs for each size. Matching
[output hashes](results/controlled/easyadmin-digests.json) also matched independently
constructed SQL values. Times include serialization and the sink, excluding the
independent reference computation. Each row shows **buffered → portable cursor**.

| Rows | SQL bytes | CLI extra Zend peak | CLI ms | Node extra Zend peak | Node ms |
| ---: | ---: | ---: | ---: | ---: | ---: |
| 1,000 | 1,034,128 | 2,709,320 → 1,200,728 | 6.62 → 6.58 | 2,700,696 → 1,191,232 | 23.55 → 23.73 |
| 20,000 | 20,710,991 | 31,642,144 → 1,200,728 | 100.92 → 100.66 | 31,633,512 → 1,191,232 | 196.70 → 191.28 |
| 100,000 | 103,598,832 | 152,907,320 → 1,200,728 | 489.91 → 447.16 | 152,947,832 → 1,191,232 | 836.10 → 817.26 |

[Browser export checks](results/controlled/writer.jsonl) used real Omeka and the
original PDO buffering constant for the native frontend. Portable PHP uses the
same numeric attribute on the staged copy. P1 and M3 read 500 rows before the
first batch and 20,001 including EOF in Chromium, Firefox, WebKit and Chrome.
M1 **FAIL** in all four with driver error 1235. Its unsupported attribute is not
a faster export. No changes were made to the application release.

[Database recovery](results/controlled/recovery.jsonl) is a separate 416-row
fixture. P1 and M3 passed all four browsers. [Real Safari](results/controlled/safari.json)
passed both operations with P1. The checks compare 29 of 32 tables, 49 foreign-key
columns, login, item and media access after reopening. [Recovery boundaries](COMPARISON.md#restore-the-portable-browser-database)
still apply. The recovery exercise excludes external files.

## Reproduce the comparisons

Use disposable, isolated checkouts. Keep generated binaries and request logs outside
the repository. Browser builds require the pinned application hosts in the
[software table](COMPARISON.md#software), their locked packages and the same release
archives. Keep the Moodle snapshot builder on the portable driver. The
[JSPI instructions](https://github.com/erseco/mysql-shim/blob/a105b334103f286edee524b2c45f7c340082c470/tests/native/mysqlnd-wasm/README.md#reproduce)
produce the optional lab inputs. Use only the plugin and the official clients.
The compiler harness is pinned by commit. Nothing here loads it in the library.

Run from the root of the evidence checkout. Supply the P1 and P2 checkouts below
as `BASE` and `CANDIDATE`, the #42 checkout as `ND`, and the directory containing
the mysqlnd, mysqli, pdo_mysql and mysqlnd_bridge manifests as `MODULES`.
Set `HOST` to an already built host with its local packages. Set `NAME` and
`VERSION` to `facturascripts 2026.85`, `omeka-s 4.3.0` or `moodle 5.3`.

```sh
set -eu
umask 077
A="$PWD/tests/native/apps"
W=$(mktemp -d)
P=$(git -C "$BASE" rev-parse HEAD)
E=$(git -C "$CANDIDATE" rev-parse HEAD)
test "$P" = 902aa59a26a3710e4543a1f526c065096b1c4811
test "$E" = ff83398f51899b89e8f61921eb22b3af2a19a86d
sh "$BASE/bin/build-dist.sh" "$W/dist1"
sh "$CANDIDATE/bin/build-dist.sh" "$W/dist2"
S="$ND/tests/native/mysqlnd/Session.php"
export BRIDGE_LINK_PACKAGES=1
for i in 1 2; do
    unset BRIDGE_EXPRESSIONS_REVISION
    if test "$i" = 2; then export BRIDGE_EXPRESSIONS_REVISION="$E"; fi
    BRIDGE_DIST="$W/dist$i" node "$A/prepare.mjs" "$NAME" "$HOST" "$W/php$i"
    node "$A/driver.mjs" "$W/php$i" "$W/nd$i" mysqlnd "$MODULES" "$S"
    node "$A/qualify.mjs" "$W/php$i" "$W/p$i" "p$i" "$P" "$VERSION"
    node "$A/qualify.mjs" "$W/nd$i" "$W/m$i" "m$i" "$P" "$VERSION"
done
for arm in p1 p2 m1 m2; do
    node "$A/run.mjs" "$W/$arm" chromium suite > "$W/$arm-check.json"
done
node "$A/bench.mjs" 10 chromium "$W/p1" "$W/p2" "$W/m2" "$W/m1" > "$W/blocks.jsonl"
node "$A/report.mjs" p1 "$W/blocks.jsonl"
node "$A/report.mjs" p2 "$W/blocks.jsonl"
node "$A/sizes.mjs" "$W/p1" "$W/blocks.jsonl" "$W/p2" "$W/m2" "$W/m1"
```

For the recorded order, run two rounds per application before advancing to the next
pair. Rotate the four input directories one place left for each pair. The example
runs a full application consecutively with the same within-application order.
The recorded files concatenate the blocks, check the same source manifests
and renumber the rounds. The reporter verifies their order. Recompute statistics
without any browser or optional binary with
`node "$A/report.mjs" p1 --compact "$A/results/integrated/timing.jsonl"`.
Run `node "$A/controlled.mjs"` to check the numeric observations and print
the other paired distributions. No raw application request data is required.
Replace the control and input to compare any pair. For ten Moodle installation rounds,
pass a final `install` argument to both qualification commands, prefix each label
with `install-` and use `CI=1` for the host's installer timeout. See the [common
installer setup](COMPARISON.md#full-suites-and-failures).

For separate operations, stage the [optional fixtures](VARIANTS.md#optional-functional-probes)
in new directories. With `INPUTS` pointing to those files, run
`node "$A/extras.mjs" "$W/p1" "$W/p1-extra" "$INPUTS"`,
`node "$A/actions.mjs" "$W/p1-extra" "$W/p1-actions"` and
`node "$A/run.mjs" "$W/p1-actions" chromium purchase`. Repeat for each arm.
Read only the operation annotations. Use `quiz` for Moodle, `plugins` for Omeka,
and `purchase`, `credit` and `plugins` for FacturaScripts. These copies do not
enter the main comparison.

### SQL and row consumption

Follow the [private capture procedure](COMPARISON.md#capture-and-replay), including
the database name written by each run. Capture once on the same portable reference
and use that exact input across variants. Pass a final `purchase` or `credit`
argument to `capture.mjs` to record the additional accounting controls.
Use the normal portable distribution for the adapters. For each M arm copy the
corresponding distribution and add only `Session.php` at its root. Set
`DBAL_VENDOR` only for Omeka. Pass the CLI plugin or its Node manifest only for
mysqlnd. Run `VERIFY=1 OPCACHE=1` and compare the files with `summary.mjs` before
timing with `VERIFY=0 OPCACHE=1`. Record the sum of `requests[].queryMs` and the
maximum of `requests[].peakBytes` per whole session. Rotate and reverse order
between repetitions. Keep the [instrumented copies](../profile/README.md)
separate and use `detail` only for event counts. Run P1, P2, M1, M2 and P0
in this order, reverse for the next round, then rotate left one position.
Repeat five times. Compare P0 separately because of its known differences.

For example, set `TRACE` to the private capture, `RT` to `cli` or `8.3` and
`BIN` to the matching plugin file or manifest. Repeat with the second distribution.

```sh
profile="$PWD/tests/native/profile"
db=$(cat "$TRACE.db")
cp -R "$W/dist1" "$W/dist-m1"
cp "$S" "$W/dist-m1/Session.php"
plain=php-mysqli
client=mysqlnd-mysqli
if test "$NAME" = omeka-s; then
    export DBAL_VENDOR="$HOST_DBAL_VENDOR"
    plain=library
    client=mysqlnd
else
    unset DBAL_VENDOR
fi
for v in 1 0; do
    VERIFY=$v OPCACHE=1 node "$profile/replay.mjs" "$RT" "$plain" "$W/dist1" "$db" "$TRACE" > "$W/p1-$v.json"
    VERIFY=$v OPCACHE=1 node "$profile/replay.mjs" "$RT" "$client" "$W/dist-m1" "$db" "$TRACE" "$BIN" > "$W/m1-$v.json"
    node "$profile/summary.mjs" "$W/p1-$v.json" "$W/m1-$v.json"
done
unset DBAL_VENDOR
node "$profile/literals.mjs" > "$W/literals.jsonl"
OPCACHE=1 node "$profile/replay.mjs" "$RT" php-mysqli "$W/dist1" lab "$W/literals.jsonl" > "$W/p1-control.json"
```

For the literal control discard the first two requests. Take the median
of each of the three named sample arrays concatenated across the remaining
ten requests and divide nanoseconds by 1,000. Repeat for ten pairs.

For the historical cursor use the [pinned #44 binary and private reference
distribution](COMPARISON.md#share-the-row-reader). Use a separate checkout with
`delegate-cursor.patch` applied for `DELEGATED_SESSION`. Only the historical
arm needs a patched distribution. The delegate uses the ordinary P1 distribution.
For example, set `OLD` to the historical distribution, `H1` to its original
session, `M3` to its replacement session, and `PLUGIN` to the matching #44 binary.

```sh
export DELEGATED_SESSION="$M3" PASSES=3 VERIFY=0
unset MODES BASELINE VERIFY_LIMIT ON_DISK
node tests/stream/matrix.mjs cli "$W/dist1" 20000 1024 10 "$OLD" "$H1" "$PLUGIN"
node tests/stream/matrix.mjs 8.3 "$W/dist1" 20000 1024 10 "$OLD" "$H1" "$MANIFEST44"
```

Repeat with the other row counts and widths in the CSV. The program fails on
a different result digest, row order, count, execution route or plugin pull count.
Keep the [fixed-limit controls](COMPARISON.md#share-the-row-reader) separate.
The [EasyAdmin commands](../../../docs/experiments/portable-cursors.md#easyadmin)
use the same writer. Use `9e9e8b2eb21dbd1fb4ca0107e0b7ffa6b2bae181` as its
buffered control, 1 GiB for PHP, and reverse each second pair.
