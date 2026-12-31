# The plugins of the three applications, on the release and on the candidate

Written by a script from the results of the runs. A verdict is of the whole path of a plugin: install, activate, create or use,
list, update, reload, uninstall. "Verified pass" means that each stage that the plugin has was seen to work and its rows were read back.

One verdict was corrected by hand on 31 December 2026: Cartography. No stage searches, so the script gave it a "verified pass", which
[omeka.json](omeka.json) still has. What the candidate fixed in it is in that file: it stores, changes and deletes its points and polygons.

| Application | Browser | verified pass | the others |
| --- | --- | ---: | --- |
| Moodle 5.3 | Chromium, the release | 19 | 24 excluded, 10 external-service dependency, 2 baseline failure, 2 unverified |
| Moodle 5.3 | Chromium, the candidate | 19 | 24 excluded, 10 external-service dependency, 2 baseline failure, 2 unverified |
| Moodle 5.3 | Firefox, the candidate | 11 | 24 excluded, 19 not run, 3 external-service dependency |
| Moodle 5.3 | Webkit, the candidate | 11 | 24 excluded, 19 not run, 3 external-service dependency |
| Omeka S 4.3.0 | Chromium, the release | 79 | 14 unverified, 7 no release for this version, 3 SQL incompatibility, 3 unsupported PHP-WASM extension, 1 baseline failure, 1 external-service dependency |
| Omeka S 4.3.0 | Chromium, the candidate | 79 | 14 unverified, 7 no release for this version, 3 SQL incompatibility, 3 unsupported PHP-WASM extension, 1 baseline failure, 1 external-service dependency |
| Omeka S 4.3.0 | Firefox, the candidate | 6 | 90 not run, 7 no release for this version, 3 SQL incompatibility, 1 unverified, 1 baseline failure |
| Omeka S 4.3.0 | Webkit, the candidate | 6 | 90 not run, 7 no release for this version, 3 SQL incompatibility, 1 unverified, 1 baseline failure |
| FacturaScripts 2026.85 | Chromium, the release | 22 | 4 excluded, 3 unverified, 2 external-service dependency, 1 unsupported PHP-WASM extension, 1 unavailable dependency, 1 SQL incompatibility |
| FacturaScripts 2026.85 | Chromium, the candidate | 22 | 4 excluded, 3 unverified, 2 external-service dependency, 1 unsupported PHP-WASM extension, 1 unavailable dependency, 1 baseline failure |
| FacturaScripts 2026.85 | Firefox, the candidate | 9 | 19 not run, 4 excluded, 1 timeout, 1 unverified |
| FacturaScripts 2026.85 | Webkit, the candidate | 9 | 19 not run, 4 excluded, 1 timeout, 1 unverified |

## Moodle 5.3

Rank: PROXY: stars of the GitHub repository that the directory names as the plugin's source. The statistics page of the directory does not answer to a script, so this is not the number of sites that have it.

| Rank | Plugin | Version | Release, Chromium | Candidate, Chromium | Firefox | WebKit | Why, when it is not a pass |
| ---: | --- | --- | --- | --- | --- | --- | --- |
| 1 | BigBlueButton BN (`mod_bigbluebuttonbn`) |  | excluded | excluded | excluded | excluded | no release declares Moodle 5.3 (newest declared: 3.9) |
| 2 | Briefing Video Conference (`mod_briefing`) |  | excluded | excluded | excluded | excluded | the source is not the plugin's repository (no version.php at its root): its stars are another project's |
| 3 | CodeRunner (`qtype_coderunner`) | 5.10.10 | external-service dependency | external-service dependency | external-service dependency | external-service dependency | Jobe sandbox server |
| 4 | Moove (`theme_moove`) | 5.3.1 | verified pass | verified pass | verified pass | verified pass |  |
| 5 | STACK (`qtype_stack`) | 4.15.0 for Moodle 4.4+ | external-service dependency | external-service dependency | external-service dependency | external-service dependency | Maxima computer algebra system |
| 6 | Level Up XP - Gamification 🏅 (`block_xp`) | 21.1 | verified pass | verified pass | verified pass | verified pass |  |
| 7 | Interactive Content – H5P (`mod_hvp`) |  | excluded | excluded | excluded | excluded | no release declares Moodle 5.3 (newest declared: 5.2) |
| 8 | Virtual Programming Lab (`mod_vpl`) | 5.0.3 | external-service dependency | external-service dependency | external-service dependency | external-service dependency | VPL execution server (only to run submissions) |
| 9 | Custom certificate (`mod_customcert`) | 5.3.7 | verified pass | verified pass | verified pass | verified pass |  |
| 10 | Bootstrap (`theme_bootstrap`) |  | excluded | excluded | excluded | excluded | no release declares Moodle 5.3 (newest declared: 3.1) |
| 11 | Boost Union (`theme_boost_union`) | v5.3-r6 | verified pass | verified pass | not run | not run |  |
| 12 | Object storage file system (`tool_objectfs`) | 2026102102 | external-service dependency | external-service dependency | not run | not run | object storage (S3, Azure, Swift) |
| 13 | Questionnaire (`mod_questionnaire`) | 5.3.3 (Build - 2026121501) | verified pass | verified pass | not run | not run |  |
| 14 | User key authentication (`auth_userkey`) |  | excluded | excluded | excluded | excluded | no release declares Moodle 5.3 (newest declared: 5.0) |
| 15 | Attendance (`mod_attendance`) | 2026111201 | verified pass | verified pass | not run | not run |  |
| 16 | SAML2 Single sign on (`auth_saml2`) | 2026110604 | baseline failure | baseline failure | not run | not run | SAML identity provider |
| 17 | Snap (`theme_snap`) |  | excluded | excluded | excluded | excluded | no release declares Moodle 5.3 (newest declared: 5.1) |
| 18 | Logstore xAPI (`logstore_xapi`) | 5.4.0 | external-service dependency | external-service dependency | not run | not run | Learning Record Store (xAPI endpoint) |
| 19 | Turnitin plagiarism plugin (`plagiarism_turnitin`) |  | excluded | excluded | excluded | excluded | no release declares Moodle 5.3 (newest declared: 5.2) |
| 20 | Configurable Reports (`block_configurable_reports`) | 5.3.4 | verified pass | verified pass | verified pass | verified pass |  |
| 21 | Oauth2 authentication plugin for Moodle (for Moodle 3.2 and earlier) (`auth_googleoauth2`) |  | excluded | excluded | excluded | excluded | no release declares Moodle 5.3 (newest declared: 3.2) |
| 22 | Code-checker (`local_codechecker`) | 5.3.0 | unverified | unverified | not run | not run |  |
| 23 | Zoom meeting (`mod_zoom`) | v5.5.3 | external-service dependency | external-service dependency | not run | not run | Zoom API account |
| 24 | Certificate (`mod_certificate`) |  | excluded | excluded | excluded | excluded | no release declares Moodle 5.3 (newest declared: 3.3) |
| 25 | Scheduler (`mod_scheduler`) |  | excluded | excluded | excluded | excluded | no release declares Moodle 5.3 (newest declared: 5.2) |
| 26 | Ad-hoc database queries (`report_customsql`) |  | excluded | excluded | excluded | excluded | no release declares Moodle 5.3 (newest declared: 5.1) |
| 27 | Static Pages (`local_staticpage`) | v5.3-r3 | verified pass | verified pass | not run | not run |  |
| 28 | Event Trigger (`tool_trigger`) | 2026120800 | verified pass | verified pass | not run | not run |  |
| 29 | xAPI Launch Link (`mod_tincanlaunch`) |  | excluded | excluded | excluded | excluded | no release declares Moodle 5.3 (newest declared: 4.1) |
| 30 | OpenID Connect Authentication (`auth_oidc`) | 5.3.2 | baseline failure | baseline failure | not run | not run | OpenID Connect provider (Microsoft Entra ID) |
| 31 | Jitsi (`mod_jitsi`) | 5.5.2 | external-service dependency | external-service dependency | not run | not run | Jitsi Meet server |
| 32 | StudentQuiz (`mod_studentquiz`) |  | excluded | excluded | excluded | excluded | no release declares Moodle 5.3 (newest declared: 5.1) |
| 33 | AI Chat Block (`block_openai_chat`) |  | excluded | excluded | excluded | excluded | no release declares Moodle 5.3 (newest declared: 5.2) |
| 34 | Trema (`theme_trema`) | 5.3.0.0 | verified pass | verified pass | not run | not run |  |
| 35 | RESTful protocol (`webservice_restful`) |  | excluded | excluded | excluded | excluded | no release declares Moodle 5.3 (newest declared: 4.5) |
| 36 | Fordson (`theme_fordson`) |  | excluded | excluded | excluded | excluded | no release declares Moodle 5.3 (newest declared: 3.9) |
| 37 | Turnitin's Moodle Direct v2 (`mod_turnitintooltwo`) | 4.5+ | external-service dependency | external-service dependency | not run | not run | Turnitin account |
| 38 | Safe Exam Browser quiz access rule (`quizaccess_safeexambrowser`) |  | excluded | excluded | excluded | excluded | no release declares Moodle 5.3 (newest declared: 3.8) |
| 39 | Boost Campus (`theme_boost_campus`) |  | excluded | excluded | excluded | excluded | no release declares Moodle 5.3 (newest declared: 3.9) |
| 40 | FilterCodes (`filter_filtercodes`) | 3.1.0 | verified pass | verified pass | not run | not run |  |
| 41 | Boost navigation fumbling (`local_boostnavigation`) |  | excluded | excluded | excluded | excluded | no release declares Moodle 5.3 (newest declared: 3.9) |
| 42 | Group choice (`mod_choicegroup`) | 1.55 for Moodle 4.3-5.3 (Build: 2026120400) | unverified | unverified | not run | not run |  |
| 43 | Offline Quiz (`mod_offlinequiz`) |  | excluded | excluded | excluded | excluded | no release declares Moodle 5.3 (newest declared: 5.2) |
| 44 | Drupal Services (`auth_drupalservices`) |  | excluded | excluded | excluded | excluded | no release declares Moodle 5.3 (newest declared: 2.8) |
| 45 | OU wiki (`mod_ouwiki`) |  | excluded | excluded | excluded | excluded | no release declares Moodle 5.3 (newest declared: 4.4) |
| 46 | Multi-factor authentication (`tool_mfa`) |  | excluded | excluded | excluded | excluded | no release declares Moodle 5.3 (newest declared: 4.2) |
| 47 | Microsoft 365 Integration (`local_o365`) | 5.3.2 | external-service dependency | external-service dependency | not run | not run | Microsoft 365 tenant |
| 48 | OU blog (`mod_oublog`) |  | excluded | excluded | excluded | excluded | no release declares Moodle 5.3 (newest declared: 4.4) |
| 49 | AI Text (`qtype_aitext`) | 2.3.0 | external-service dependency | external-service dependency | not run | not run | AI provider |
| 64 | Checklist activity (`mod_checklist`) | 4.1.0.9 | verified pass | verified pass | verified pass | verified pass |  |
| 73 | Completion Progress (`block_completion_progress`) | Version for Moodle 4.5 onwards | verified pass | verified pass | verified pass | verified pass |  |
| 89 | Formulas question type (`qtype_formulas`) | 6.4.0 | verified pass | verified pass | verified pass | verified pass |  |
| 101 | Moodleoverflow (`mod_moodleoverflow`) | v5.3-r3 | verified pass | verified pass | verified pass | verified pass |  |
| 107 | Enrol by user profile fields (`enrol_attributes`) | 2.20 for Moodle 4.1-5.2 (build 2026120900) | verified pass | verified pass | not run | not run |  |
| 109 | Workplace course certificate (`mod_coursecertificate`) | 5.0.13 | verified pass | verified pass | verified pass | verified pass |  |
| 138 | Course size (`report_coursesize`) | 2025121009 | verified pass | verified pass | verified pass | verified pass |  |
| 156 | Surveypro (`mod_surveypro`) | 5.3 | verified pass | verified pass | verified pass | verified pass |  |

## Omeka S 4.3.0

Rank: downloads of the releases of each module, from the official catalog. It is not a number of installations.

| Rank | Plugin | Version | Release, Chromium | Candidate, Chromium | Firefox | WebKit | Why, when it is not a pass |
| ---: | --- | --- | --- | --- | --- | --- | --- |
| 1 | CSVImport | 2.7.0 | verified pass | verified pass | verified pass | verified pass |  |
| 2 | IiifServer | 3.6.38 | verified pass | verified pass | verified pass | verified pass |  |
| 3 | Common | 3.4.98 | unverified | unverified | unverified | unverified | every stage passed with the module active and no statement failed, but it adds no page, API resource, form, block, data type or asset of its own that could be asked for |
| 4 | Access | 3.4.52 | verified pass | verified pass | verified pass | verified pass |  |
| 5 | Log | 3.4.46 | verified pass | verified pass | verified pass | verified pass |  |
| 6 | BulkEdit | 3.4.42 | unverified | unverified | not run | not run | every stage passed with the module active and no statement failed, but it adds no page, API resource, form, block, data type or asset of its own that could be asked for |
| 7 | ImageServer | 3.6.30 | verified pass | verified pass | not run | not run |  |
| 8 | CustomVocab | 2.1.0 | verified pass | verified pass | not run | not run |  |
| 9 | Mapping | 2.4.2 | SQL incompatibility | SQL incompatibility | SQL incompatibility | SQL incompatibility | every stage passed; 1 statement(s) failed and the module went on |
| 10 | ValueSuggest | 1.22.1 | verified pass | verified pass | not run | not run |  |
| 11 | AdvancedResourceTemplate | 3.4.58 | verified pass | verified pass | not run | not run |  |
| 12 | NumericDataTypes | 1.15.0 | verified pass | verified pass | verified pass | verified pass |  |
| 13 | UniversalViewer | 3.6.18-p4.4.4 | verified pass | verified pass | not run | not run |  |
| 14 | AdvancedSearch | 3.4.71 | baseline failure | baseline failure | baseline failure | baseline failure | stage operate: api resource search_engines: HTTP 500 — Call to undefined method AdvancedSearch\Entity\SearchEngine::getEngineAdapter() |
| 15 | CSSEditor | 1.3.2 | unverified | unverified | not run | not run | every stage passed with the module active and no statement failed, but it adds no page, API resource, form, block, data type or asset of its own that could be asked for |
| 16 | EasyAdmin | 3.4.55 | verified pass | verified pass | verified pass | verified pass |  |
| 17 | FileSideload | 1.7.2 | verified pass | verified pass | not run | not run |  |
| 18 | BlockPlus | 3.4.49 | verified pass | verified pass | not run | not run |  |
| 19 | BulkExport | 3.4.44 | verified pass | verified pass | not run | not run |  |
| 20 | MetadataBrowse | 1.6.1 | verified pass | verified pass | not run | not run |  |
| 21 | Reference | 3.4.67 | verified pass | verified pass | not run | not run |  |
| 22 | OaiPmhRepository | 3.4.14 | verified pass | verified pass | not run | not run |  |
| 23 | NdeTermennetwerk | 1.4.0 | unverified | unverified | not run | not run | every stage passed with the module active and no statement failed, but it adds no page, API resource, form, block, data type or asset of its own that could be asked for |
| 24 | Collecting | 1.14.0 | verified pass | verified pass | not run | not run |  |
| 25 | ItemCarouselBlock | 1.4.1 | verified pass | verified pass | not run | not run |  |
| 26 | PdfEmbed | 1.3.1 | unverified | unverified | not run | not run | every stage passed with the module active and no statement failed, but it adds no page, API resource, form, block, data type or asset of its own that could be asked for |
| 27 | Omeka2Importer | 1.5.1 | verified pass | verified pass | not run | not run |  |
| 28 | FacetedBrowse | 1.10.2 | verified pass | verified pass | not run | not run |  |
| 29 | BulkImport | 3.4.68 | verified pass | verified pass | not run | not run |  |
| 30 | Mirador | 3.4.19-p4.3.0 | verified pass | verified pass | not run | not run |  |
| 31 | Search | 0.23.2 | verified pass | verified pass | not run | not run |  |
| 32 | ExtractText | 2.1.1 | verified pass | verified pass | not run | not run |  |
| 33 | HideProperties | 1.3.1 | verified pass | verified pass | not run | not run |  |
| 34 | Sharing | 1.5.0 | verified pass | verified pass | not run | not run |  |
| 35 | CustomOntology | 3.4.7 | verified pass | verified pass | not run | not run |  |
| 36 | ItemSetsTree | 0.8.0 | verified pass | verified pass | not run | not run |  |
| 37 | AnyCloud | 3.2.1 | verified pass | verified pass | not run | not run |  |
| 38 | Export |  | no release for this version | no release for this version | no release for this version | no release for this version | incompatible host version: no release in the catalog accepts Omeka S 4.3.0 (latest asks for ^1.0.0 \|\| ^2.0.0 \|\| ^3.0.0) |
| 39 | Timeline | 3.4.32 | verified pass | verified pass | not run | not run |  |
| 40 | Hierarchy | 1.3.0 | verified pass | verified pass | not run | not run |  |
| 41 | Solr | 0.27.0 | verified pass | verified pass | not run | not run |  |
| 42 | GoogleAnalytics | 1.3.1 | verified pass | verified pass | not run | not run |  |
| 43 | Guest | 3.4.48 | verified pass | verified pass | not run | not run |  |
| 44 | EasyInstall |  | no release for this version | no release for this version | no release for this version | no release for this version | incompatible host version: no release in the catalog accepts Omeka S 4.3.0 (latest asks for ^3.1.0) |
| 45 | Scripto | 1.5.3 | external-service dependency | external-service dependency | not run | not run | stage operate: Missing MediaWiki API URL |
| 46 | AdvancedSearchPlus |  | no release for this version | no release for this version | no release for this version | no release for this version | incompatible host version: no release in the catalog accepts Omeka S 4.3.0 (latest asks for ^3.0.0) |
| 47 | ContactUs | 3.4.36 | verified pass | verified pass | not run | not run |  |
| 48 | BlocksDisposition | 3.4.7 | verified pass | verified pass | not run | not run |  |
| 49 | ZoteroImport | 1.4.0 | verified pass | verified pass | not run | not run |  |
| 50 | ArchiveRepertory | 3.15.19 | verified pass | verified pass | not run | not run |  |
| 51 | Folksonomy | 3.4.12 | verified pass | verified pass | not run | not run |  |
| 52 | Menu | 3.4.19 | verified pass | verified pass | not run | not run |  |
| 53 | Datavis | 1.5.1 | verified pass | verified pass | not run | not run |  |
| 54 | EUCookieBar | 3.4.6 | verified pass | verified pass | not run | not run |  |
| 55 | DataTypeRdf | 3.4.19 | verified pass | verified pass | not run | not run |  |
| 56 | ActivityLog | 1.0.2 | verified pass | verified pass | not run | not run |  |
| 57 | CleanUrl | 3.17.19 | verified pass | verified pass | not run | not run |  |
| 58 | Statistics | 3.4.15 | verified pass | verified pass | not run | not run |  |
| 59 | Group | 3.4.8 | verified pass | verified pass | not run | not run |  |
| 60 | RestrictedSites | 2.3 | verified pass | verified pass | not run | not run |  |
| 61 | AnalyticsSnippet | 3.4.9 | unverified | unverified | not run | not run | every stage passed with the module active and no statement failed, but it adds no page, API resource, form, block, data type or asset of its own that could be asked for |
| 62 | IiifPresentation | 1.1.2 | unverified | unverified | not run | not run | every stage passed with the module active and no statement failed, but it adds no page, API resource, form, block, data type or asset of its own that could be asked for |
| 63 | SimpleCarousel |  | no release for this version | no release for this version | no release for this version | no release for this version | incompatible host version: no release in the catalog accepts Omeka S 4.3.0 (latest asks for ^1.1.0) |
| 64 | Adminer | 3.4.18-p6.3.2 | unsupported PHP-WASM extension | unsupported PHP-WASM extension | not run | not run | stage operate: Undefined constant PDO::MYSQL_ATTR_SSL_CA |
| 65 | SearchSolr | 3.5.79 | unsupported PHP-WASM extension | unsupported PHP-WASM extension | not run | not run | stage operate: Undefined constant  Common Stdlib SODIUM_CRYPTO_SECRETBOX_KEYBYTES |
| 66 | DataTypeGeometry | 3.4.10 | SQL incompatibility | SQL incompatibility | SQL incompatibility | SQL incompatibility | every stage passed; 2 statement(s) failed and the module went on |
| 67 | FieldsAsTags | 1.1.0 | verified pass | verified pass | not run | not run |  |
| 68 | AltText |  | no release for this version | no release for this version | no release for this version | no release for this version | incompatible host version: no release in the catalog accepts Omeka S 4.3.0 (latest asks for ^3.1.0) |
| 69 | DspaceConnector | 1.7.1 | verified pass | verified pass | not run | not run |  |
| 70 | SingleSignOn | 3.4.31 | verified pass | verified pass | not run | not run |  |
| 71 | RightsStatements | 1.2.1 | verified pass | verified pass | not run | not run |  |
| 72 | Wikidata | 1.6.0 | verified pass | verified pass | not run | not run |  |
| 73 | CreateMissingThumbnails | 0.3.0 | verified pass | verified pass | not run | not run |  |
| 74 | UriDereferencer | 1.5.0 | verified pass | verified pass | not run | not run |  |
| 75 | PageBlocks | 1.3 | verified pass | verified pass | not run | not run |  |
| 76 | Osii | 1.5.0 | verified pass | verified pass | not run | not run |  |
| 77 | Sitemaps | 1.1 | unverified | unverified | not run | not run | every stage passed with the module active and no statement failed, but it adds no page, API resource, form, block, data type or asset of its own that could be asked for |
| 78 | DerivativeImages |  | no release for this version | no release for this version | no release for this version | no release for this version | incompatible host version: no release in the catalog accepts Omeka S 4.3.0 (latest asks for ^3.0.0) |
| 79 | Annotate | 3.4.14 | verified pass | verified pass | not run | not run |  |
| 80 | Coins | 3.1.0 | unverified | unverified | not run | not run | every stage passed with the module active and no statement failed, but it adds no page, API resource, form, block, data type or asset of its own that could be asked for |
| 81 | Lockout | 3.4.9 | verified pass | verified pass | not run | not run |  |
| 82 | DataCleaning | 1.1.1 | verified pass | verified pass | not run | not run |  |
| 83 | jQueryUI | 1.12.1 | unverified | unverified | not run | not run | every stage passed with the module active and no statement failed, but it adds no page, API resource, form, block, data type or asset of its own that could be asked for |
| 84 | ItemCopy | 1.0.1 | verified pass | verified pass | not run | not run |  |
| 85 | Contribute | 3.4.43 | verified pass | verified pass | not run | not run |  |
| 86 | TwoFactorAuth | 3.4.8 | verified pass | verified pass | not run | not run |  |
| 87 | Shortcode | 3.4.17 | unverified | unverified | not run | not run | every stage passed with the module active and no statement failed, but it adds no page, API resource, form, block, data type or asset of its own that could be asked for |
| 88 | FreeSpace | 1.0.1 | verified pass | verified pass | not run | not run |  |
| 89 | SimplePdf | 1.0.2 | unverified | unverified | not run | not run | every stage passed with the module active and no statement failed, but it adds no page, API resource, form, block, data type or asset of its own that could be asked for |
| 90 | ExtractMetadata | 1.2.1 | verified pass | verified pass | not run | not run |  |
| 91 | OctopusViewer | 0.10.6 | verified pass | verified pass | not run | not run |  |
| 92 | InverseProperties | 1.1.1 | verified pass | verified pass | not run | not run |  |
| 93 | UnApi | 1.3.0 | unverified | unverified | not run | not run | every stage passed with the module active and no statement failed, but it adds no page, API resource, form, block, data type or asset of its own that could be asked for |
| 94 | Mapper | 3.4.10 | verified pass | verified pass | not run | not run |  |
| 95 | UserProfile | 3.4.13 | verified pass | verified pass | not run | not run |  |
| 96 | FedoraConnector | 1.7.1 | verified pass | verified pass | not run | not run |  |
| 97 | DerivativeMedia | 3.4.19 | verified pass | verified pass | not run | not run |  |
| 98 | RdfDatatype |  | no release for this version | no release for this version | no release for this version | no release for this version | incompatible host version: no release in the catalog accepts Omeka S 4.3.0 (latest asks for ^1.1.0 \|\| ^2.0.0) |
| 99 | ExtractOcr | 3.4.6 | verified pass | verified pass | not run | not run |  |
| 100 | ResourceMeta | 1.1.0 | verified pass | verified pass | not run | not run |  |
| 101 | PersistentIdentifiers | 1.2.1 | verified pass | verified pass | not run | not run |  |
| 102 | DataRepositoryConnector | 1.5.0 | verified pass | verified pass | not run | not run |  |
| 103 | ZoteroCitations | 1.0.0 | verified pass | verified pass | not run | not run |  |
| 104 | Comment | 3.4.21 | verified pass | verified pass | not run | not run |  |
| 105 | Ldap | 0.7.0 | unsupported PHP-WASM extension | unsupported PHP-WASM extension | not run | not run | stage install: requires PHP ldap extension |
| 106 | BulkImportFiles | 3.4.9 | verified pass | verified pass | not run | not run |  |
| 107 | CopyResources | 1.0.2 | unverified | unverified | not run | not run | every stage passed with the module active and no statement failed, but it adds no page, API resource, form, block, data type or asset of its own that could be asked for |
| 109 | Cartography | 3.4.5 | SQL incompatibility | SQL incompatibility | SQL incompatibility | SQL incompatibility | every stage passed; its search by box is error 1305 (`MBRContains()`), and MySQL answers it with nothing |

## FacturaScripts 2026.85

Rank: the order by downloads of the official catalog, which publishes no figure.

| Rank | Plugin | Version | Release, Chromium | Candidate, Chromium | Firefox | WebKit | Why, when it is not a pass |
| ---: | --- | --- | --- | --- | --- | --- | --- |
| 1 | Informes | 4.42 | verified pass | verified pass | verified pass | verified pass |  |
| 2 | Backup | 3.8 | verified pass | verified pass | verified pass | verified pass |  |
| 3 | StockAvanzado | 4.9 | verified pass | verified pass | verified pass | verified pass |  |
| 4 | POS | 2.91 | verified pass | verified pass | verified pass | verified pass |  |
| 5 | Servicios | 4.5 | verified pass | verified pass | verified pass | verified pass |  |
| 6 | Modelo347 | 3.7 | verified pass | verified pass | not run | not run |  |
| 7 | Verifactu | 1.52 | external-service dependency | external-service dependency | not run | not run | records are signed with a certificate and sent to the tax agency (AEAT); a requirement cannot be saved until the year is configured with them; stages that need it: create |
| 9 | Modelo303 | 3.7 | unverified | unverified | not run | not run | stages not run: update (the form does not let "periodo" be changed once the record is saved, and no other field is named for it) |
| 11 | Proyectos | 5.32 | verified pass | verified pass | not run | not run |  |
| 12 | Tickets | 3.22 | unsupported PHP-WASM extension | unsupported PHP-WASM extension | not run | not run | PHP php83: Se requiere la extensión intl en la configuración de PHP |
| 13 | FS2017Migrator | 3.2 | unavailable dependency | unavailable dependency | not run | not run | it migrates the tables of a FacturaScripts 2017 database, and a new site has none |
| 14 | AsientosPredefinidos | 3.7 | verified pass | verified pass | not run | not run |  |
| 15 | fsRepublicaDominicana | 1.4 | SQL incompatibility | baseline failure | timeout | timeout | failed stages: invoice, create; crashes: 0 |
| 16 | Modelo130 | 5.1 | verified pass | verified pass | not run | not run |  |
| 17 | Modelo111 | 2.6 | unverified | unverified | not run | not run | every stage passed, but the site has no withholdings: Modelo 111 is computed without an error, on nothing |
| 18 | Shopeame | 2.5 | external-service dependency | external-service dependency | not run | not run | the catalog comes from the Shopeame service after registering the company there |
| 19 | Ubicaciones | 4.04 | verified pass | verified pass | not run | not run |  |
| 20 | NeoTheme | 3.1 | verified pass | verified pass | not run | not run |  |
| 21 | Randomizer | 4.1 | verified pass | verified pass | not run | not run |  |
| 22 | Bootemas | 2.2 | verified pass | verified pass | not run | not run |  |
| 23 | FacturaPDF1 | 2.6 | verified pass | verified pass | not run | not run |  |
| 24 | Comisiones | 2.5 | verified pass | verified pass | not run | not run |  |
| 26 | Modelo115 | 1.8 | verified pass | verified pass | not run | not run |  |
| 27 | Contratos | 2.2 | verified pass | verified pass | not run | not run |  |
| 29 | PlazosPago | 3.1 | verified pass | verified pass | not run | not run |  |
| 58 | QuickCreate | 7.5 | verified pass | verified pass | verified pass | verified pass |  |
| 84 | CommandPalette | 2.2 | verified pass | verified pass | verified pass | verified pass |  |
| 86 | ServiceRenewals | 1.7 | verified pass | verified pass | verified pass | verified pass |  |
| 128 | ModelosIGIC | 1.4 | unverified | unverified | unverified | unverified | every stage passed, but the seeded invoice has VAT of the peninsula, not IGIC: Modelo 420 is computed without an error, on nothing |
|  | MultiCompany |  | verified pass | verified pass | verified pass | verified pass |  |
| 8 | Anticipos |  | excluded | excluded | excluded | excluded | paid (19 EUR, 12 months) |
| 10 | PlantillasPDF |  | excluded | excluded | excluded | excluded | paid (19.99 EUR, 24 months) |
| 25 | CSVimport |  | excluded | excluded | excluded | excluded | paid (24.99 EUR, 24 months) |
| 28 | Facturae |  | excluded | excluded | excluded | excluded | paid (19.99 EUR, 24 months) |
