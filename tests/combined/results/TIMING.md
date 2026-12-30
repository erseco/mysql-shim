# The rounds of the three applications

Written by `node tests/combined/report.mjs --markdown tests/combined/results/timing/*.jsonl`: release 0.3.0 against the whole series, in pairs.

### moodle, chromium 161.0.8219.4

32 valid rounds of 32 attempts (AB 16, BA 16); 0 excluded. Same number of statements in both arms in 0 rounds. Flows that failed: none.

| Measure | Pairs | Baseline median (MAD) | Candidate median (MAD) | p95 baseline / candidate | Candidate − baseline [95 %] | Ratio [95 %] | Pairs where the candidate is lower | Reading |
|---|---|---|---|---|---|---|---|---|
| time: cold-start (ms) | 32 | 6498 (82.55) | 6548 (89.15) | 6669 / 6784 | 75.30 [-11.95, 128] | 1.008 [0.994, 1.018] | 12/32 | no measurable change |
| time: course (ms) | 32 | 5010 (39.05) | 5120 (28.40) | 5371 / 5325 | 118 [84.40, 142] | 1.022 [1.014, 1.029] | 5/32 | no measurable change |
| time: quiz-attempt (ms) | 32 | 5292 (107) | 5463 (21.25) | 5413 / 5497 | 161 [138, 266] | 1.032 [1.026, 1.055] | 4/32 | no measurable change |
| time: reload (ms) | 32 | 5579 (90.55) | 5591 (99.45) | 5704 / 5739 | 65.50 [-12.35, 92.40] | 1.002 [0.992, 1.027] | 11/32 | no measurable change |
| memory: JS heap peak (bytes) | 32 | 129712468 (12416590) | 89054198 (10615878) | 183160060 / 161665460 | -17474618 [-34997494, -1332692] | 0.687 [0.628, 0.914] | 22/32 | lower |
| memory: WebAssembly memory (bytes) | 32 | 280559616 (0.00) | 280559616 (8355840) | 324403200 / 299368448 | -10223616 [-18808832, 0.00] | 1.000 [0.937, 1.000] | 19/32 | no measurable change |
| storage: database (bytes) | 32 | 10149888 (0.00) | 10186752 (0.00) | 10149888 / 10186752 | 36864 [36864, 36864] | 1.004 [1.004, 1.004] | 0/32 | no measurable change |

### moodle, firefox 162.0.1

10 valid rounds of 10 attempts (AB 5, BA 5); 0 excluded. Same number of statements in both arms in 0 rounds. Flows that failed: none.

| Measure | Pairs | Baseline median (MAD) | Candidate median (MAD) | p95 baseline / candidate | Candidate − baseline [95 %] | Ratio [95 %] | Pairs where the candidate is lower | Reading |
|---|---|---|---|---|---|---|---|---|
| time: cold-start (ms) | 10 | 11112 (30.10) | 11330 (34.55) | n/a | 170 [80.75, 299] | 1.020 [1.011, 1.024] | 0/10 | no measurable change |
| time: course (ms) | 10 | 6376 (21.20) | 6516 (34.80) | n/a | 127 [84.40, 182] | 1.022 [1.015, 1.028] | 0/10 | no measurable change |
| time: quiz-attempt (ms) | 10 | 6458 (21.85) | 6565 (22.95) | n/a | 144 [65.80, 173] | 1.017 [1.010, 1.026] | 1/10 | no measurable change |
| time: reload (ms) | 10 | 9678 (60.65) | 9737 (57.80) | n/a | 62.05 [-24.45, 114] | 1.006 [0.996, 1.013] | 2/10 | no measurable change |
| memory: WebAssembly memory (bytes) | 10 | 274071552 (1867776) | 274071552 (0.00) | n/a | 0.00 [-12648448, 1867776] | 1.000 [0.915, 1.046] | 3/10 | no measurable change |
| storage: database (bytes) | 10 | 10149888 (0.00) | 10186752 (0.00) | n/a | 36864 [36864, 36864] | 1.004 [1.004, 1.004] | 0/10 | no measurable change |

### moodle, webkit 27.2

10 valid rounds of 10 attempts (AB 5, BA 5); 0 excluded. Same number of statements in both arms in 0 rounds. Flows that failed: none.

| Measure | Pairs | Baseline median (MAD) | Candidate median (MAD) | p95 baseline / candidate | Candidate − baseline [95 %] | Ratio [95 %] | Pairs where the candidate is lower | Reading |
|---|---|---|---|---|---|---|---|---|
| time: cold-start (ms) | 10 | 5972 (49.35) | 5950 (66.05) | n/a | -38.65 [-118, 167] | 0.996 [0.985, 1.033] | 7/10 | no measurable change |
| time: course (ms) | 10 | 4646 (13.45) | 4755 (20.05) | n/a | 109 [91.50, 151] | 1.023 [1.018, 1.031] | 0/10 | no measurable change |
| time: quiz-attempt (ms) | 10 | 5396 (89.45) | 5534 (34.35) | n/a | 158 [47.10, 343] | 1.026 [1.010, 1.064] | 1/10 | no measurable change |
| time: reload (ms) | 10 | 5429 (94.20) | 5494 (105) | n/a | 115 [16.45, 260] | 1.012 [0.978, 1.070] | 2/10 | no measurable change |
| memory: WebAssembly memory (bytes) | 10 | 277315584 (27885568) | 280559616 (0.00) | n/a | 0.00 [-43843584, 25296896] | 1.012 [0.865, 1.072] | 5/10 | no measurable change |
| storage: database (bytes) | 10 | 10149888 (0.00) | 10186752 (0.00) | n/a | 36864 [36864, 36864] | 1.004 [1.004, 1.004] | 0/10 | no measurable change |

### omeka, chromium 161.0.8219.4

32 valid rounds of 32 attempts (AB 16, BA 16); 0 excluded. Same number of statements in both arms in 0 rounds. Flows that failed: mapping-radius-search: baseline 32, candidate 0.

| Measure | Pairs | Baseline median (MAD) | Candidate median (MAD) | p95 baseline / candidate | Candidate − baseline [95 %] | Ratio [95 %] | Pairs where the candidate is lower | Reading |
|---|---|---|---|---|---|---|---|---|
| time: cold-start (ms) | 32 | 2153 (38.45) | 2183 (48.45) | 2255 / 2255 | 37.70 [10.90, 70.05] | 1.014 [0.982, 1.031] | 10/32 | no measurable change |
| time: item-with-values (ms) | 32 | 4319 (41.55) | 4359 (42.85) | 4526 / 4557 | 17.65 [-73.75, 61.20] | 1.009 [0.978, 1.027] | 15/32 | no measurable change |
| time: exact-property-search (ms) | 32 | 1880 (7.40) | 1890 (7.05) | 1908 / 1909 | 14.75 [0.850, 23.30] | 1.005 [1.001, 1.011] | 11/32 | no measurable change |
| time: full-text-search (ms) | 32 | 1453 (6.70) | 1503 (5.45) | 1478 / 1522 | 50.45 [45.60, 54.40] | 1.034 [1.031, 1.037] | 0/32 | no measurable change |
| time: reload (ms) | 32 | 1421 (15.40) | 1427 (14.20) | 1459 / 1450 | -2.55 [-10.40, 16.90] | 1.004 [0.996, 1.013] | 18/32 | no measurable change |
| memory: JS heap peak (bytes) | 32 | 20092632 (40660) | 20131475 (9326) | 20139198 / 20162430 | 33088 [10690, 53514] | 1.002 [1.001, 1.004] | 7/32 | no measurable change |
| memory: WebAssembly memory (bytes) | 32 | 174850048 (0.00) | 168165376 (12779520) | 174850048 / 180944896 | 5406720 [4718592, 6094848] | 0.962 [0.889, 1.035] | 9/32 | no measurable change |
| storage: database (bytes) | 32 | 827392 (0.00) | 827392 (0.00) | 827392 / 827392 | 0.00 [0.00, 0.00] | 1.000 [1.000, 1.000] | 0/32 | no measurable change |

### omeka, firefox 162.0.1

10 valid rounds of 10 attempts (AB 5, BA 5); 0 excluded. Same number of statements in both arms in 0 rounds. Flows that failed: mapping-radius-search: baseline 10, candidate 0.

| Measure | Pairs | Baseline median (MAD) | Candidate median (MAD) | p95 baseline / candidate | Candidate − baseline [95 %] | Ratio [95 %] | Pairs where the candidate is lower | Reading |
|---|---|---|---|---|---|---|---|---|
| time: cold-start (ms) | 10 | 4425 (48.35) | 4384 (49.85) | n/a | -1.10 [-101, 258] | 0.991 [0.977, 1.062] | 5/10 | no measurable change |
| time: item-with-values (ms) | 10 | 4969 (13.00) | 4984 (28.00) | n/a | 15.50 [-23.00, 77.00] | 1.003 [0.996, 1.014] | 4/10 | no measurable change |
| time: exact-property-search (ms) | 10 | 2192 (6.00) | 2194 (5.50) | n/a | 8.50 [-10.00, 17.00] | 1.001 [0.995, 1.007] | 4/10 | no measurable change |
| time: full-text-search (ms) | 10 | 1731 (2.00) | 1780 (7.50) | n/a | 45.00 [40.50, 54.00] | 1.028 [1.024, 1.033] | 0/10 | no measurable change |
| time: reload (ms) | 10 | 3157 (23.35) | 3198 (37.40) | n/a | 33.15 [-9.80, 70.45] | 1.013 [0.997, 1.021] | 3/10 | no measurable change |
| storage: database (bytes) | 10 | 827392 (0.00) | 827392 (0.00) | n/a | 0.00 [0.00, 0.00] | 1.000 [1.000, 1.000] | 0/10 | no measurable change |

### omeka, webkit 27.2

10 valid rounds of 10 attempts (AB 5, BA 5); 0 excluded. Same number of statements in both arms in 0 rounds. Flows that failed: mapping-radius-search: baseline 10, candidate 0.

| Measure | Pairs | Baseline median (MAD) | Candidate median (MAD) | p95 baseline / candidate | Candidate − baseline [95 %] | Ratio [95 %] | Pairs where the candidate is lower | Reading |
|---|---|---|---|---|---|---|---|---|
| time: cold-start (ms) | 10 | 2052 (24.50) | 1986 (15.00) | n/a | -66.25 [-93.80, -2.80] | 0.968 [0.959, 1.001] | 8/10 | no measurable change |
| time: item-with-values (ms) | 10 | 4279 (19.00) | 4301 (24.50) | n/a | 31.00 [-28.00, 224] | 1.005 [0.994, 1.052] | 4/10 | no measurable change |
| time: exact-property-search (ms) | 10 | 1813 (7.00) | 1832 (7.00) | n/a | 21.50 [9.00, 31.00] | 1.010 [1.006, 1.019] | 0/10 | no measurable change |
| time: full-text-search (ms) | 10 | 1348 (3.50) | 1387 (3.50) | n/a | 36.00 [27.00, 46.00] | 1.029 [1.021, 1.033] | 0/10 | no measurable change |
| time: reload (ms) | 10 | 1270 (12.85) | 1288 (21.00) | n/a | 9.45 [-25.50, 72.30] | 1.014 [0.985, 1.061] | 3/10 | no measurable change |
| storage: database (bytes) | 10 | 827392 (0.00) | 827392 (0.00) | n/a | 0.00 [0.00, 0.00] | 1.000 [1.000, 1.000] | 0/10 | no measurable change |

### facturascripts, chromium 161.0.8219.4

32 valid rounds of 32 attempts (AB 16, BA 16); 0 excluded. Same number of statements in both arms in 0 rounds. Flows that failed: none.

| Measure | Pairs | Baseline median (MAD) | Candidate median (MAD) | p95 baseline / candidate | Candidate − baseline [95 %] | Ratio [95 %] | Pairs where the candidate is lower | Reading |
|---|---|---|---|---|---|---|---|---|
| time: cold-start (ms) | 32 | 3157 (22.10) | 3210 (27.25) | 3236 / 3416 | 51.10 [37.70, 72.20] | 1.017 [1.010, 1.023] | 8/32 | no measurable change |
| time: customer (ms) | 32 | 584 (10.30) | 592 (11.90) | 613 / 624 | 7.05 [-7.95, 19.60] | 1.014 [0.994, 1.030] | 15/32 | no measurable change |
| time: product (ms) | 32 | 1955 (17.45) | 1966 (19.95) | 2000 / 2010 | 17.85 [-0.450, 30.60] | 1.005 [0.998, 1.017] | 11/32 | no measurable change |
| time: invoice (ms) | 32 | 2075 (10.20) | 2092 (7.75) | 2101 / 2123 | 19.75 [9.60, 26.50] | 1.008 [1.003, 1.013] | 6/32 | no measurable change |
| time: reload (ms) | 32 | 1122 (24.40) | 1146 (23.10) | 1187 / 1208 | 22.45 [3.35, 34.20] | 1.021 [1.007, 1.043] | 9/32 | no measurable change |
| memory: JS heap peak (bytes) | 32 | 27948894 (5020652) | 28462784 (3693544) | 33095596 / 32480728 | -83954 [-2153976, 2289192] | 1.018 [0.841, 1.326] | 16/32 | no measurable change |
| memory: WebAssembly memory (bytes) | 32 | 96665600 (0.00) | 96665600 (0.00) | 115998720 / 96665600 | 0.00 [-9666560, 0.00] | 1.000 [0.833, 1.000] | 11/32 | no measurable change |
| storage: database (bytes) | 32 | 2789376 (0.00) | 2801664 (0.00) | 2789376 / 2801664 | 12288 [12288, 12288] | 1.004 [1.004, 1.004] | 0/32 | no measurable change |

### facturascripts, firefox 162.0.1

10 valid rounds of 10 attempts (AB 5, BA 5); 0 excluded. Same number of statements in both arms in 0 rounds. Flows that failed: none.

| Measure | Pairs | Baseline median (MAD) | Candidate median (MAD) | p95 baseline / candidate | Candidate − baseline [95 %] | Ratio [95 %] | Pairs where the candidate is lower | Reading |
|---|---|---|---|---|---|---|---|---|
| time: cold-start (ms) | 10 | 5436 (41.30) | 5531 (51.10) | n/a | 76.85 [37.40, 114] | 1.018 [1.000, 1.022] | 1/10 | no measurable change |
| time: customer (ms) | 10 | 773 (44.50) | 786 (22.95) | n/a | -45.10 [-56.50, 61.65] | 1.016 [0.934, 1.086] | 6/10 | no measurable change |
| time: product (ms) | 10 | 2440 (13.55) | 2445 (21.95) | n/a | 15.75 [-34.25, 55.45] | 1.002 [0.988, 1.022] | 4/10 | no measurable change |
| time: invoice (ms) | 10 | 2400 (4.30) | 2404 (14.75) | n/a | 12.30 [-8.60, 35.00] | 1.002 [0.995, 1.015] | 3/10 | no measurable change |
| time: reload (ms) | 10 | 2840 (31.90) | 2920 (26.95) | n/a | 82.10 [28.50, 121] | 1.028 [1.002, 1.046] | 1/10 | no measurable change |
| memory: WebAssembly memory (bytes) | 10 | 96665600 (0.00) | 96665600 (0.00) | n/a | 0.00 [-19333120, 0.00] | 1.000 [0.833, 1.000] | 4/10 | no measurable change |
| storage: database (bytes) | 10 | 2789376 (0.00) | 2801664 (0.00) | n/a | 12288 [12288, 12288] | 1.004 [1.004, 1.004] | 0/10 | no measurable change |

### facturascripts, webkit 27.2

10 valid rounds of 10 attempts (AB 5, BA 5); 0 excluded. Same number of statements in both arms in 0 rounds. Flows that failed: none.

| Measure | Pairs | Baseline median (MAD) | Candidate median (MAD) | p95 baseline / candidate | Candidate − baseline [95 %] | Ratio [95 %] | Pairs where the candidate is lower | Reading |
|---|---|---|---|---|---|---|---|---|
| time: cold-start (ms) | 10 | 3707 (67.40) | 3783 (43.95) | n/a | 54.60 [27.70, 96.05] | 1.021 [0.995, 1.040] | 1/10 | no measurable change |
| time: customer (ms) | 10 | 597 (7.90) | 599 (9.40) | n/a | 2.35 [-7.45, 10.20] | 1.003 [0.975, 1.029] | 3/10 | no measurable change |
| time: product (ms) | 10 | 1957 (2.75) | 1966 (4.80) | n/a | 11.05 [-1.10, 16.00] | 1.005 [1.000, 1.008] | 3/10 | no measurable change |
| time: invoice (ms) | 10 | 2120 (2.65) | 2137 (3.80) | n/a | 19.10 [-0.900, 31.70] | 1.008 [1.003, 1.012] | 3/10 | no measurable change |
| time: reload (ms) | 10 | 1649 (49.35) | 1653 (26.75) | n/a | 1.20 [-56.90, 50.30] | 1.003 [0.954, 1.032] | 5/10 | no measurable change |
| memory: WebAssembly memory (bytes) | 10 | 96665600 (0.00) | 96665600 (0.00) | n/a | 0.00 [-19333120, 0.00] | 1.000 [0.833, 1.000] | 3/10 | no measurable change |
| storage: database (bytes) | 10 | 2789376 (0.00) | 2801664 (0.00) | n/a | 12288 [12288, 12288] | 1.004 [1.004, 1.004] | 0/10 | no measurable change |

### SQL statements of tests/workload/bench.php, PHP 8.4.29

32 valid rounds of 32 attempts (AB 16, BA 16); 0 excluded. Same number of statements in both arms in 0 rounds. Flows that failed: none.

| Measure | Pairs | Baseline median (MAD) | Candidate median (MAD) | p95 baseline / candidate | Candidate − baseline [95 %] | Ratio [95 %] | Pairs where the candidate is lower | Reading |
|---|---|---|---|---|---|---|---|---|
| time: SELECT by primary key (ms) | 32 | 0.00830 (0.000100) | 0.00880 (0.00) | 0.00850 / 0.00900 | 0.000500 [0.000400, 0.000500] | 1.060 [1.048, 1.060] | 0/32 | higher |
| time: SELECT by a text, sorted (ms) | 32 | 0.0318 (0.000250) | 0.0333 (0.000250) | 0.0322 / 0.0343 | 0.00160 [0.00140, 0.00195] | 1.047 [1.044, 1.058] | 0/32 | no measurable change |
| time: SELECT with a join (ms) | 32 | 0.0133 (0.000100) | 0.0138 (0.000100) | 0.0135 / 0.0140 | 0.000500 [0.000400, 0.000550] | 1.038 [1.030, 1.045] | 0/32 | no measurable change |
| time: INSERT of one row (ms) | 32 | 0.0251 (0.000250) | 0.0267 (0.000250) | 0.0256 / 0.0273 | 0.00150 [0.00130, 0.00150] | 1.064 [1.055, 1.070] | 0/32 | higher |
| time: INSERT with a DATETIME (ms) | 32 | 0.0435 (0.000350) | 0.0463 (0.000350) | 0.0447 / 0.0474 | 0.00270 [0.00260, 0.00300] | 1.064 [1.057, 1.074] | 0/32 | higher |
| time: INSERT of 500 rows (ms) | 32 | 1.21 (0.00635) | 1.23 (0.00970) | 1.24 / 1.27 | 0.0130 [0.00815, 0.0245] | 1.015 [1.009, 1.020] | 5/32 | no measurable change |
| time: UPDATE by primary key (ms) | 32 | 0.0125 (0.000100) | 0.0188 (0.000200) | 0.0129 / 0.0193 | 0.00620 [0.00600, 0.00640] | 1.504 [1.484, 1.516] | 0/32 | higher |
| time: DELETE by primary key (ms) | 32 | 0.0125 (0.0000500) | 0.0130 (0.000100) | 0.0128 / 0.0133 | 0.000400 [0.000400, 0.000500] | 1.040 [1.032, 1.048] | 0/32 | no measurable change |
| time: information_schema.columns (ms) | 32 | 0.00400 (0.00) | 0.00410 (0.00) | 0.00410 / 0.00430 | 0.000100 [0.000100, 0.000200] | 1.025 [1.025, 1.050] | 0/32 | no measurable change |
| time: GROUP BY of 5,000 rows (ms) | 32 | 0.456 (0.00290) | 0.458 (0.00385) | 0.463 / 0.474 | 0.00165 [-0.00155, 0.00390] | 1.005 [0.996, 1.012] | 13/32 | no measurable change |
| time: SELECT of 10,000 rows (ms) | 32 | 1.47 (0.0256) | 1.46 (0.0203) | 1.52 / 1.53 | 0.00605 [-0.00870, 0.0145] | 0.996 [0.983, 1.009] | 15/32 | no measurable change |
| time: ORDER BY of 20,000 numbers (ms) | 32 | 0.691 (0.0148) | 0.687 (0.0120) | 0.717 / 0.724 | -0.00710 [-0.0130, 0.00955] | 0.995 [0.980, 1.020] | 18/32 | no measurable change |
| time: ORDER BY of 20,000 texts (ms) | 32 | 3.48 (0.0272) | 3.50 (0.0175) | 3.59 / 3.54 | 0.0238 [-0.0181, 0.0366] | 1.006 [1.000, 1.011] | 14/32 | no measurable change |
| time: CREATE TABLE (ms) | 32 | 0.426 (0.00310) | 0.436 (0.00305) | 0.435 / 0.446 | 0.0113 [0.00665, 0.0125] | 1.023 [1.017, 1.029] | 3/32 | no measurable change |
| time: ALTER TABLE (ms) | 32 | 0.702 (0.00725) | 0.766 (0.00580) | 0.720 / 0.786 | 0.0627 [0.0559, 0.0675] | 1.091 [1.081, 1.098] | 0/32 | higher |

### SQL statements of tests/workload/bench.php, PHP-WASM 8.3

16 valid rounds of 16 attempts (AB 8, BA 8); 0 excluded. Same number of statements in both arms in 0 rounds. Flows that failed: none.

| Measure | Pairs | Baseline median (MAD) | Candidate median (MAD) | p95 baseline / candidate | Candidate − baseline [95 %] | Ratio [95 %] | Pairs where the candidate is lower | Reading |
|---|---|---|---|---|---|---|---|---|
| time: SELECT by primary key (ms) | 16 | 0.0373 (0.000300) | 0.0391 (0.000400) | n/a | 0.00140 [0.000850, 0.00190] | 1.048 [1.030, 1.059] | 2/16 | no measurable change |
| time: SELECT by a text, sorted (ms) | 16 | 0.142 (0.000800) | 0.150 (0.00100) | n/a | 0.00790 [0.00670, 0.00885] | 1.054 [1.045, 1.061] | 0/16 | higher |
| time: SELECT with a join (ms) | 16 | 0.0449 (0.000250) | 0.0466 (0.000350) | n/a | 0.00150 [0.00110, 0.00210] | 1.037 [1.028, 1.043] | 0/16 | no measurable change |
| time: INSERT of one row (ms) | 16 | 0.0548 (0.000600) | 0.0590 (0.000450) | n/a | 0.00435 [0.00385, 0.00480] | 1.077 [1.068, 1.090] | 0/16 | higher |
| time: INSERT with a DATETIME (ms) | 16 | 0.119 (0.000550) | 0.124 (0.00130) | n/a | 0.00490 [0.00370, 0.00660] | 1.040 [1.028, 1.052] | 0/16 | no measurable change |
| time: INSERT of 500 rows (ms) | 16 | 4.20 (0.0116) | 4.23 (0.0224) | n/a | 0.0388 [0.0155, 0.0680] | 1.008 [1.003, 1.014] | 2/16 | no measurable change |
| time: UPDATE by primary key (ms) | 16 | 0.0378 (0.000300) | 0.0545 (0.000500) | n/a | 0.0171 [0.0165, 0.0174] | 1.442 [1.430, 1.464] | 0/16 | higher |
| time: DELETE by primary key (ms) | 16 | 0.0338 (0.000450) | 0.0350 (0.000450) | n/a | 0.00115 [0.000600, 0.00170] | 1.034 [1.020, 1.050] | 2/16 | no measurable change |
| time: information_schema.columns (ms) | 16 | 0.0236 (0.000150) | 0.0239 (0.000150) | n/a | 0.000400 [0.000100, 0.000600] | 1.015 [1.004, 1.024] | 4/16 | no measurable change |
| time: GROUP BY of 5,000 rows (ms) | 16 | 1.75 (0.0259) | 1.74 (0.00865) | n/a | -0.00200 [-0.0185, 0.0156] | 0.994 [0.985, 1.009] | 8/16 | no measurable change |
| time: SELECT of 10,000 rows (ms) | 16 | 3.27 (0.0286) | 3.27 (0.0207) | n/a | -0.00335 [-0.0296, 0.0381] | 1.003 [0.996, 1.013] | 8/16 | no measurable change |
| time: ORDER BY of 20,000 numbers (ms) | 16 | 3.33 (0.0472) | 3.29 (0.0174) | n/a | -0.00555 [-0.0723, 0.0251] | 0.989 [0.969, 1.004] | 9/16 | no measurable change |
| time: ORDER BY of 20,000 texts (ms) | 16 | 9.86 (0.0467) | 9.83 (0.0351) | n/a | -0.0265 [-0.0659, 0.00170] | 0.996 [0.993, 1.003] | 11/16 | no measurable change |
| time: CREATE TABLE (ms) | 16 | 1.05 (0.00410) | 1.07 (0.00590) | n/a | 0.0112 [0.00670, 0.0150] | 1.011 [1.004, 1.017] | 3/16 | no measurable change |
| time: ALTER TABLE (ms) | 16 | 2.01 (0.0146) | 2.18 (0.00860) | n/a | 0.172 [0.152, 0.188] | 1.086 [1.074, 1.093] | 0/16 | higher |

### The recorded sessions of the three applications

`../workload/sessions.php`: each request in a new PHP, the two libraries in turns.

Moodle 5.3.2, PHP 8.4, without OPcache:

```text
release 8.18 s
series 8.74 s
series 8.74 s
release 8.20 s
release 8.15 s
series 8.76 s
series 8.75 s
release 8.18 s
65725 statements in 361 requests, 4 rounds, PHP 8.4.29
               seconds    lowest-highest    times   median request  refused  peak MB
release           8.18         8.15-8.20     1.00           9.3 ms        5     50.1
series            8.75         8.74-8.76     1.07           9.8 ms        5     50.1
```

Moodle 5.3.2, PHP-WASM 8.3:

```text
release 14.49 s
series 15.57 s
series 15.58 s
release 14.50 s
release 14.50 s
series 15.56 s
series 15.56 s
release 14.52 s
65725 statements in 361 requests, 4 rounds, PHP 8.3
               seconds    lowest-highest    times   median request  refused  peak MB
release          14.50       14.49-14.52     1.00          13.1 ms        5     49.8
series           15.57       15.56-15.58     1.07          14.2 ms        5     49.8
```

Omeka S 4.3.0, PHP 8.4, without OPcache:

```text
release 4.79 s
series 5.15 s
series 5.13 s
release 4.78 s
release 4.79 s
series 5.15 s
series 5.13 s
release 4.79 s
release 4.79 s
series 5.14 s
series 5.13 s
release 4.79 s
6365 statements in 288 requests, 6 rounds, PHP 8.4.29
               seconds    lowest-highest    times   median request  refused  peak MB
release           4.79         4.78-4.79     1.00          15.1 ms        1      9.5
series            5.14         5.13-5.15     1.07          16.0 ms        1      9.9
```

Omeka S 4.3.0, PHP-WASM 8.3:

```text
release 3.12 s
series 3.41 s
series 3.38 s
release 3.12 s
release 3.12 s
series 3.39 s
series 3.38 s
release 3.12 s
release 3.17 s
series 3.36 s
series 3.39 s
release 3.16 s
6365 statements in 288 requests, 6 rounds, PHP 8.3
               seconds    lowest-highest    times   median request  refused  peak MB
release           3.12         3.12-3.17     1.00           6.6 ms        1      9.0
series            3.39         3.36-3.41     1.09           7.0 ms        1      9.4
```

FacturaScripts 2026.85, PHP 8.4, without OPcache:

```text
release 3.05 s
series 3.18 s
series 3.19 s
release 3.04 s
release 3.05 s
series 3.17 s
series 3.18 s
release 3.04 s
release 3.05 s
series 3.22 s
series 3.18 s
release 3.06 s
12603 statements in 113 requests, 6 rounds, PHP 8.4.29
               seconds    lowest-highest    times   median request  refused  peak MB
release           3.05         3.04-3.06     1.00          15.6 ms        1     20.0
series            3.18         3.17-3.22     1.04          16.4 ms        0     20.3
```

FacturaScripts 2026.85, PHP-WASM 8.3:

```text
release 4.74 s
series 4.90 s
series 4.93 s
release 4.78 s
release 4.70 s
series 4.88 s
series 4.97 s
release 4.72 s
release 4.72 s
series 4.89 s
series 4.88 s
release 4.74 s
12603 statements in 113 requests, 6 rounds, PHP 8.3
               seconds    lowest-highest    times   median request  refused  peak MB
release           4.74         4.70-4.78     1.00           8.6 ms        1     17.6
series            4.90         4.88-4.97     1.03           9.7 ms        0     17.9
```
