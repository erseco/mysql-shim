// Restricted to this disposable, authenticated browser's Omeka fixture.
if (in_array($_POST['mapping'] ?? '', ['create', 'verify'], true)) {
    $services = $application->getServiceManager();
    if (!$services->get('Omeka\AuthenticationService')->hasIdentity()) {
        throw new RuntimeException('An authenticated Omeka session is required.');
    }
    $api = $services->get('Omeka\ApiManager');
    $items = $api->search('items', ['fulltext_search' => 'Tenerife'])->getContent();
    if (count($items) !== 1 || (string) $items[0]->displayTitle() !== 'Tenerife España Ελληνικά') {
        throw new RuntimeException('Full-text search lost the multilingual item.');
    }
    if ($_POST['mapping'] === 'create') {
        $api->create('mapping_features', [
            'o:item' => ['o:id' => $items[0]->id()],
            'o:label' => 'Canary Islands',
            'o-module-mapping:geography-type' => 'Point',
            'o-module-mapping:geography-coordinates' => [-16.5, 28.5],
        ]);
    }
    $features = $api->search('mapping_features')->getContent();
    if (count($features) !== 1) {
        throw new RuntimeException('Unexpected number of mapping features.');
    }
    $answers[] = $features[0]->geographyCoordinates();
}
