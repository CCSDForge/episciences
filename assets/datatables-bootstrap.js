// DataTables 3 (Bootstrap 3 styling), self-hosted via webpack. Only used on pages rendering a
// DataTable. DataTables 3 needs no jQuery: when the global jQuery of the page is loaded (logged-in
// users, see Episciences_View_Helper_JQuery_Container), it registers $.fn.DataTable / $.fn.dataTable
// on it, so the existing $(table).DataTable() calls keep working.
import 'datatables.net-bs/css/dataTables.bootstrap.min.css';
// Imported by package name, the same specifier the Bootstrap integration requires internally: a
// file path would resolve to a second module and bundle and run DataTables twice.
import DataTable from 'datatables.net-bs';

// Behaviour of DataTables 1.10 kept by the tables of the application:
// - every row is rendered at once (scripts select rows of other pages by id, e.g. after a deletion);
// - a click on a header sorts ascending then descending, without a third "unsorted" state.
DataTable.defaults.deferRender = false;
DataTable.defaults.column.orderSequence = ['asc', 'desc'];

window.DataTable = DataTable;
