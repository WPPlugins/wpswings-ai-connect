/**
 * A semantic table in a sideways-scrolling wrapper. The first column is the row header.
 */

/**
 * @param {Object}                                props         Props.
 * @param {string}                                props.label   Accessible name (the id of the heading that names the table).
 * @param {Object[]}                              props.columns Columns: key, label, hidden (visually hidden label), align.
 * @param {Object[]}                              props.rows    Rows.
 * @param {(row: Object) => string}               props.rowKey  Key of a row.
 * @param {(row: Object, key: string) => Element} props.cell    Content of a cell.
 */
export default function DataTable( { label, columns, rows, rowKey, cell } ) {
	return (
		// The wrapper scrolls on small screens; it is focusable so keyboard users can scroll it.

		<div
			className="wps-ai-table-wrap"
			tabIndex={ 0 }
			aria-labelledby={ label }
			role="region"
		>
			<table className="wps-ai-table" aria-labelledby={ label }>
				<thead>
					<tr>
						{ columns.map( ( col ) => (
							<th
								key={ col.key }
								scope="col"
								className={
									col.align ? `is-${ col.align }` : undefined
								}
							>
								{ col.hidden ? (
									<span className="screen-reader-text">
										{ col.label }
									</span>
								) : (
									col.label
								) }
							</th>
						) ) }
					</tr>
				</thead>
				<tbody>
					{ rows.map( ( row ) => (
						<tr key={ rowKey( row ) }>
							{ columns.map( ( col, i ) => {
								const Tag = 0 === i ? 'th' : 'td';
								return (
									<Tag
										key={ col.key }
										scope={ 0 === i ? 'row' : undefined }
										className={
											col.align
												? `is-${ col.align }`
												: undefined
										}
									>
										{ cell( row, col.key ) }
									</Tag>
								);
							} ) }
						</tr>
					) ) }
				</tbody>
			</table>
		</div>
	);
}
