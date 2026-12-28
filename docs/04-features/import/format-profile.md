# File format profile

Each allocation and closure import stores a small profile of its source file, so operators can see which IVENA export
variants are in use (#1993). The profile is information only: it does not change how the file is imported, whether a
run passes, statistics, data quality or the score, and nobody is notified about a new variant.

## When it is recorded

The [file layout pre-check](import-pipeline.md#file-layout-pre-check) (`ImportFileStructureCheck`) already reads every
record of the file before a run maps any row. The same read collects the profile (`FileFormatProfileCollector`, an
observer of `SplCsvRowReader`); there is no second pass over the file. `ImportFileStructureGuard` puts it on the import:

- when the file passes, on the loaded import, written with the start of the run (`import.run.started`);
- when the file fails as `format_unsupported`, together with the failure, so the profile of an unsupported variant is
  kept as well.

Every run that reads the file writes the profile again, so a reprocess fills it for imports from before v0.4-beta.
Runs that never read the file (missing source file, superseded run) leave the stored profile as it is. A legacy
message without run id reads the file like a run and writes the profile too (#2337). A file without a readable header has no profile.

## Stored facts

`import.format_profile` (JSONB, value object `ImportFileFormatProfile`, version 1; excluded from the audit log). `null`
means "not recorded yet"; a profile of an unknown version reads as `null` too.

| Fact | Field(s) | How it is determined |
|---|---|---|
| Encoding | `encoding` | The encoding the reader converts from: `UTF-8`, `ISO-8859-1` or `CP850` (`EncodingDetector`, first 8 KB; CP850 when the bytes spell more German umlauts in CP850 than in ISO-8859-1, #2653). A file with only ASCII characters reads as `UTF-8`. |
| Byte order mark | `byte_order_mark` | The file starts with the UTF-8 byte order mark `EF BB BF`. |
| Line endings | `record_endings` (`crlf`, `lf`, `cr`) | How the header and each data record end. A last record without a line break is not counted. Shown as one style, `mixed` when several occur, or `none`. A file with CR line endings is read with CR converted to LF (#2338); the profile still counts the file's own CRs (an LF in such a file would be counted as CR as well). |
| Line breaks inside fields | `line_breaks_in_fields` | Line breaks inside the header and the data records, i.e. inside quoted fields. |
| Quoting | `quoted_fields`, `unquoted_fields` | Fields of the header and the data records that start with `"`. A quoted field ends at the first run of quotes that is followed by `;` or the end of the record, so unescaped inner quotes (`"STEMI "OMI""`) do not split it. Shown as *all*, *partial* or *none*. |
| Records | `records` | Data records the reader returns (blank records are skipped), as the pre-check counts them. |
| Multi-line records | `multi_line_records`, `max_lines_per_record` | Records that span several physical lines, and the most lines of one record. |
| Longest record | `longest_record`, `longest_record_bytes` | Record number (header = record 1, as in reject line numbers) and length in bytes (UTF-8, without the line break). The first of equally long records. |
| Column count | `header_columns`, `records_with_other_column_count` | Columns of the header, and data records with another number of fields. |
| Unknown columns | `unknown_columns` | Normalized header names that the importer of the type neither reads (a required column or one of the optional columns the mappers, the dispatch area source or the row type detection read) nor leaves out on purpose (`ImportFileStructureCheck::KNOWN_IGNORED_HEADERS`, see [import-pipeline.md](import-pipeline.md#ignored-columns) and [closure-import.md](closure-import.md#ignored-columns); collected from the profiles of the production mirror, #2331). A column of a new IVENA export variant, an empty header cell (`col_N`) or a header whose umlauts were lost in a wrong encoding shows up here. |
| Closure layout | `grouped_records` | Closure imports only (`null` otherwise): records whose `Fachgebiet`, `Fachbereich` or `Behandlungsdringlichkeit` hold several lines, i.e. several departments in one record ([closure-import.md](closure-import.md), #1003). *Grouped* when at least one record is grouped, otherwise *flat*. |
| Repaired records | `repaired_records` | Closure records joined from the pieces of a [torn remark](closure-import.md#torn-remarks) (#3492); 0 in profiles stored before v0.5-beta. Shown on the import page, not in the lines below. |

## Where it is shown

- **Admin import detail page** (`/admin/import/{id}`, administrators only): fieldset *File format* with one line per
  fact, or *Not recorded yet*. Not in the admin import list.
- **Console report** `app:import:format-profiles`: the variants in use per hospital and import type. A variant is
  the combination of encoding and byte order mark, line ending style, quoting, single- or multi-line records, closure
  layout, column count and unknown columns; counts that differ from file to file (records, longest record) are left
  out. For each variant the report shows the number of imports and the latest import with its date, and at the end
  the number of imports without a profile. Read only; `--hospital=<id>` and `--type=allocation|closure` limit it.

```bash
php bin/console app:import:format-profiles
php bin/console app:import:format-profiles --hospital=12 --type=closure
```
