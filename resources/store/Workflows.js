workflows.store.Workflows = function ( cfg ) {
	this.total = 0;
	cfg.remoteSort = true;
	cfg.remoteFilter = true;
	cfg.path = '';

	workflows.store.Workflows.parent.call( this, cfg );
};

OO.inheritClass( workflows.store.Workflows, OOJSPlus.ui.data.store.RemoteRestStore );

workflows.store.Workflows.prototype.doLoadData = function () {
	const dfd = $.Deferred();

	workflows.list.filtered( {
		filter: this.filters || {},
		sort: this.sorters || {},
		offset: this.offset,
		limit: this.limit
	} ).done(
		( response ) => {
			if ( !response.hasOwnProperty( 'workflows' ) ) {
				dfd.reject();
				return;
			}

			response.results = response.workflows;
			dfd.resolve( this.processResponse( response ) );
		}
	).fail( ( e ) => {
		dfd.reject( e );
	} );

	return dfd.promise();
};

workflows.store.Workflows.prototype.getTotal = function () {
	return this.total;
};
