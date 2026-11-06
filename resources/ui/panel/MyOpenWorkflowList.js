( function ( mw, $ ) {
	workflows.ui.panel.MyOpenWorkflowList = function ( cfg ) {
		cfg = $.extend( {
			padded: true,
			expanded: false
		}, cfg || {} );
		this.stateId = cfg.stateId || 'workflows-myopen-grid';

		workflows.ui.panel.MyOpenWorkflowList.parent.call( this, cfg );

		this.store = new workflows.store.Workflows( {
			pageSize: 10,
			filter: {
				active: { type: 'boolean', operator: 'eq', value: true },
				assigned_to_me: { type: 'boolean', operator: 'eq', value: true }
			}
		} );

		this.grid = this.makeGrid();
		this.$element.append( this.$grid );
	};

	OO.inheritClass( workflows.ui.panel.MyOpenWorkflowList, OO.ui.PanelLayout );

	workflows.ui.panel.MyOpenWorkflowList.prototype.makeGrid = function () {
		this.$grid = $( '<div>' );

		const gridCfg = {
			deletable: false,
			style: 'differentiate-rows',
			stateId: this.stateId,
			exportable: true,
			columns: {
				has_notice: {
					headerText: mw.message( 'workflows-ui-overview-details-has-notice-label' ).text(),
					invisibleLabel: true,
					type: 'icon',
					width: 35,
					valueParser: function ( val ) {
						return val ? 'alert' : '';
					},
					exportValue: function ( val ) {
						return val ? 'true' : 'false';
					}
				},
				title: {
					headerText: mw.message( 'workflows-ui-overview-details-workflow-type-label' ).text(),
					type: 'text',
					filter: {
						type: 'text'
					},
					sortable: true,
					autoClosePopup: true
				},
				page_prefixed_text: {
					headerText: mw.message( 'workflows-ui-overview-details-section-page' ).text(),
					type: 'url',
					urlProperty: 'page_link',
					sortable: true,
					filter: {
						type: 'text'
					},
					autoClosePopup: true
				},
				initiator: {
					headerText: mw.message( 'workflows-ui-overview-details-initiator-column' ).text(),
					type: 'user',
					hidden: true
				},
				assignee: {
					headerText: mw.message( 'workflows-ui-overview-details-section-assignee' ).text(),
					type: 'user',
					hidden: true,
					valueParser: function ( val ) {
						const $layout = $( '<div>' );
						for ( let i = 0; i < val.length; i++ ) {
							if ( i > 2 ) {
								$layout.append( '...' );
								return new OO.ui.HtmlSnippet( $layout );
							}
							$layout.append( $( val[ i ] ).css( { display: 'block' } ) );
						}
						return new OO.ui.HtmlSnippet( $layout );
					},
					// Values are user page links, export all names, not just the first three
					exportValue: function ( val ) {
						return ( val || [] ).map( ( link ) => new OO.ui.HtmlSnippet( link ) );
					}
				},
				state: {
					headerText: mw.message( 'workflows-ui-overview-details-state-column' ).text(),
					valueParser: function () {
						const stateLabel = mw.message( 'workflows-ui-overview-details-state-running' ).text();
						return new OO.ui.LabelWidget( {
							label: stateLabel,
							title: stateLabel,
							classes: [ 'workflow-state', 'workflow-state-icon-running' ]
						} ).$element;
					},
					width: 90,
					sortable: true,
					autoClosePopup: true
				},
				start_ts: {
					headerText: mw.message( 'workflows-ui-overview-details-start-time-column' ).text(),
					type: 'date',
					display: 'start_formatted',
					sortable: true
				},
				last_ts: {
					headerText: mw.message( 'workflows-ui-overview-details-last-time-column' ).text(),
					type: 'date',
					display: 'last_formatted',
					sortable: true
				}
			},
			store: this.store,
			// Export all rows matching the current filters and sorting, with the visible columns
			provideExportData: () => this.grid.getExportData(),
			showExportCount: true
		};

		const grid = new OOJSPlus.ui.data.GridWidget( gridCfg );
		grid.setColumnsVisibility( grid.visibleColumns );
		this.$grid.html( grid.$element );
		return grid;
	};
}( mediaWiki, jQuery ) );
