// Synthetic customer, invoice and credit note in an otherwise fresh company.
STEPS.credit = [
  [
    "SELECT r.codserie, r.neto, r.totaliva, r.total FROM facturascli r JOIN facturascli s ON s.idfactura=r.idfacturarect",
    [["R", "-92.28", "-15.26", "-107.54"]],
  ],
  [
    "SELECT referencia, cantidad, pvpunitario, dtopor, iva, pvptotal FROM lineasfacturascli WHERE idlinearect IS NOT NULL ORDER BY idlinea",
    [["0001", "-3", "19.99", "0", "21", "-59.97"], ["1", "-7", "1.35", "0", "4", "-9.45"], ["01", "-2", "12.7", "10", "10", "-22.86"]],
  ],
  [
    "SELECT p.codsubcuenta, p.debe, p.haber FROM partidas p JOIN facturascli f ON f.idasiento=p.idasiento WHERE f.idfacturarect IS NOT NULL ORDER BY p.codsubcuenta",
    [["4300000001", "0", "107.54"], ["4770000004", "0.38", "0"], ["4770000010", "2.29", "0"], ["4770000021", "12.59", "0"], ["7080000000", "92.28", "0"]],
  ],
  [
    "SELECT COUNT(*), ROUND(SUM(neto), 2), ROUND(SUM(totaliva), 2), ROUND(SUM(total), 2) FROM facturascli",
    [["2", "0", "0", "0"]],
  ],
];
