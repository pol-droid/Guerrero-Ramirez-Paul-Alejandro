(function(window,document,$){

function handleError( err, cTries, doRetry ) {
    console.log( err ) ;
    if( err ) {
        if( 403 == err.status && cTries < 5 ) {
            // Forbidden, most likely userRateLimitExceeded
            setTimeout( doRetry, 
                1000 * Math.pow( 2, cTries ) + Math.random() * 1000 ) ;
        }
        else if( 401 == err.status ) {
            // Unauthorized
            window.location.href = window.location.href.split( '#' )[ 0 ] ; 
        }
        else if( 404 == err.status ) {
            // OneDrive returns 404 if no html file is found
            var looking = document.querySelector( '#looking' ) ;
            looking.classList.add( 'hidden' ) ;

            var done = document.querySelector( '#nofile' ) ;
            done.classList.remove( 'hidden' ) ;
        }
    }
}

function gdResolveFileRecord( id, fileRecs, accessToken, tokenType, cTries ) {
    cTries = cTries || 0 ;

    var fileRec = fileRecs[ id ] ;
    if( !( fileRec && fileRec.parent 
        && !fileRecs.hasOwnProperty( fileRec.parent ) ) )
        return ;

    fileRec.wip = true ;
    fileRecs[ fileRec.parent ] = {
        'wip': true
    } ;

    urlFileRec = 'https://www.googleapis.com/drive/v3/files/'
        + fileRec.parent + '?fields=name%2Cparents' ;
    $.ajax({
        'url': urlFileRec,
        'beforeSend': function( xhr ){
            xhr.setRequestHeader( 'Authorization', tokenType + ' ' + accessToken ) ;
        },
        'success': (function( id ){
            return function( data ){
                fileRec = fileRecs[ id ] ;
                fileRec.wip = false ; 

                fileRecs[ fileRec.parent ] = { 
                    'name': data.name,
                    'uri': encodeURIComponent( data.name ),
                    'wip': false
                } ;
                if( data.parents )
                    // rec.parent is not root, and not resolved yet
                    fileRecs[ fileRec.parent ].parent = data.parents[ 0 ] ;
                else {
                    // Parent is root
                    fileRecs[ fileRec.parent ].isRoot = true ;
                }
            }
        })( id ),
        'error': (function( id ){
            return function( err ) {
                fileRec = fileRecs[ id ] ;
                fileRec.wip = false ;
                delete fileRecs[ fileRec.parent ] ;

                handleError( err, cTries, function(){
                    gdResolveFileRecord( id, fileRecs, accessToken, tokenType, cTries++ ) ;
                } ) ;
            } ;
        })( id )
    }) ;
}

var idRoot ;

function gdResolveFiles( fileRecs, accessToken, tokenType ) {
    var cEntries = 0, cResolved = 0 ;
    for( var id in fileRecs )
        if( fileRecs.hasOwnProperty( id ) ) {
            cEntries++ ;
            var fileRec = fileRecs[ id ] ;
            if( fileRec.wip )
                continue ;
            else if( !fileRec.parent )
                cResolved++ ;
            else if( fileRecs.hasOwnProperty( fileRec.parent ) 
                && !fileRecs[ fileRec.parent ].wip && idRoot ) {
                    
                var parentRec = fileRecs[ fileRec.parent ] ;
                if( parentRec.isRoot ) {
                    fileRec.name = '/' + fileRec.name ;
                    fileRec.uri = '/' + fileRec.uri ;
                    if( idRoot != fileRec.parent )
                        fileRec[ 'unreachable' ] = true ;
                    delete fileRec.parent ;
                    cResolved++ ;
                }
                else {
                    fileRec.name = parentRec.name + '/' + fileRec.name ;
                    fileRec.uri = parentRec.uri + '/' + fileRec.uri ;
                    fileRec.parent = parentRec.parent ; 
                }
            }
            else if( !fileRec.isRoot ) 
                setTimeout( (function( id ) {
                    return function() {
                        gdResolveFileRecord( id, fileRecs, accessToken, tokenType, 0 ) ;
                    } ;
                })( id ), ( cEntries + 1 ) * 300 ) ; // Spread out the calls
        }

    return cResolved / cEntries ;
}

function gdUpdateContent( serviceBase, target, accessToken, tokenType, cTries ) {
    cTries = cTries || 0 ;

    var urlListHtml = 'https://www.googleapis.com/drive/v3/files'
        + '?corpus=user&pageSize=1000&q=mimeType%3D\'text%2Fhtml\'+and+not+trashed'
        + '&fields=files(id%2Cname%2Cparents%2Cpermissions%2Cshared%2CwebContentLink)'
        + '&orderBy=modifiedTime%20desc' ;
    $.ajax({
        'url': urlListHtml,
        'beforeSend': function( xhr ){
            xhr.setRequestHeader( 'Authorization', tokenType + ' ' + accessToken ) ;
        },
        'success': function( data ) {
            if( data && data.files && data.files.length > 0 ) {

                var fileRecs = {} ;
                for( var iFile = 0; iFile < data.files.length; iFile++ ) {
                    var fileRec = data.files[ iFile ] ;
                    var pub = false ;
                    if( fileRec.permissions && fileRec.permissions.length > 0 ) {
                        for( var p = 0; !pub && p < fileRec.permissions.length; p++ )
                            if( 'anyone' == fileRec.permissions[ p ].type )
                                pub = true ;
                    }
                    else
                        pub = fileRec.shared ;

                    if( pub && fileRec.id && fileRec.name && fileRec.parents 
                        && fileRec.webContentLink )
                        fileRecs[ fileRec.id ] = {
                            'name': ( 'index.html' == fileRec.name ? '' : fileRec.name ),
                            'uri': ( 'index.html' == fileRec.name 
                                ? '' : encodeURIComponent( fileRec.name ) ),
                            'parent': fileRec.parents[ 0 ], // Follow first parent
                            'mimeType': 'text/html'
                        } ;
                }

                var hTimer = setInterval( function() {
                    var pctComplete = gdResolveFiles( fileRecs, accessToken, tokenType ) ;
                    if( 1 == pctComplete || isNaN( pctComplete ) ) {
                        clearInterval( hTimer ) ;
                        var htmls = [] ;
                        for( var id in fileRecs )
                            if( fileRecs.hasOwnProperty( id ) 
                                && 'text/html' == fileRecs[ id ][ 'mimeType' ]
                                && !fileRecs[ id ][ 'unreachable' ] )

                                htmls.push( fileRecs[ id ] ) ;

                        htmls.sort( function( a, b ){
                            var pathA = a.name.split( '/' ), depthA = pathA.length,
                                pathB = b.name.split( '/' ), depthB = pathB.length ;
                            var iDepth = 0, order = 0 ;

                            while( 0 == order && iDepth < depthA && iDepth < depthB ) {
                                order = pathA[ iDepth ].localeCompare( pathB[ iDepth ] ) ;
                                iDepth++ ;
                            }
                            if( 0 == order )
                                order = depthA - depthB ;

                            return order ;
                        } ) ;
                        
                        for( var i = 0; i < htmls.length; i++ ) {
                            var fileRec = htmls[ i ] ;
                            var li = document.createElement( 'li' ) ;
                            var a = document.createElement( 'a' ) ;
                            var txt = document.createTextNode( 'https://' + punycode.toUnicode( serviceBase ) + fileRec.name ) ;
                            a.setAttribute( 'href', 'https://' + serviceBase + fileRec.uri ) ;
                            a.setAttribute( 'target', '_blank' ) ;
                            a.appendChild( txt ) ;
                            li.appendChild( a ) ;

                            var htmlLinks = document.querySelector( 'ul#htmlLinks' ) ;
                            htmlLinks.appendChild( li ) ;
                        }

                        var looking = document.querySelector( '#looking' ) ;
                        looking.classList.add( 'hidden' ) ;

                        var result = document.querySelector( 0 == htmls.length ? '#nofile' : '#found' ) ;
                        result.classList.remove( 'hidden' ) ;
                    }
                }, 500 ) ;
            }
            else {
                var looking = document.querySelector( '#looking' ) ;
                looking.classList.add( 'hidden' ) ;
                var nofile = document.querySelector( '#nofile' ) ;
                nofile.classList.remove( 'hidden' ) ;
            }
        },
        'error': function( err ) {
            handleError( err, cTries, function(){
                gdUpdateContent( serviceBase, target, accessToken, tokenType, cTries++ ) ;
            } ) ;
        }
    }) ;

    var urlRootId = 'https://www.googleapis.com/drive/v3/files/root?fields=id' ;
    setTimeout( function(){
        $.ajax({
            'url': urlRootId,
            'beforeSend': function( xhr ){
                xhr.setRequestHeader( 'Authorization', tokenType + ' ' + accessToken ) ;
            },
            'success': function( data ){
                idRoot = data.id ;
            }
        }) ;
    }, 250 ) ;
}

function odUpdateContent( serviceBase, target, accessToken, tokenType, cTries ) {
    cTries = cTries || 0 ;

    var search = 'html' ;
    var urlListHtml = 'https://graph.microsoft.com/v1.0/me/drive/root/search(q=\''
        + encodeURIComponent( search ) + '\')?$select=name,file,parentReference,shared' ;
    $.ajax({
        'url': urlListHtml,
        'beforeSend': function( xhr ){
            xhr.setRequestHeader( 'Authorization', tokenType + ' ' + accessToken ) ;
        },
        'success': function( data ) {
            //console.log( data ) ;
            if( data.value ) {
                var cFilesShown = 0 ;

                for( var i = 0; i < data.value.length; i++ ) {
                    var fileRec = data.value[ i ] ;
                    var mimeType ;
                    if( fileRec.file && fileRec.file.mimeType )
                        mimeType = fileRec.file.mimeType ;

                    if( fileRec.parentReference && fileRec.parentReference.path 
                        && fileRec.name
                        && 'text/html' == mimeType ) 
                    { 
                        var fullPath = fileRec.parentReference.path
                            .replace( '/drive/root:', '' ) + '/' 
                            + ( 'index.html' == fileRec.name 
                                ? '' : encodeURIComponent( fileRec.name ) ) ;
                        var li = document.createElement( 'li' ) ;
                        var a = document.createElement( 'a' ) ;
                        var txt = document.createTextNode( 'https://' + punycode.toUnicode( serviceBase ) + fullPath ) ;
                        a.setAttribute( 'href', 'https://' + serviceBase + fullPath ) ;
                        a.setAttribute( 'target', '_blank' ) ;
                        a.appendChild( txt ) ;
                        li.appendChild( a ) ;

                        var htmlLinks = document.querySelector( 'ul#htmlLinks' ) ;
                        htmlLinks.appendChild( li ) ;

                        cFilesShown++ ;
                    }
                }

                var looking = document.querySelector( '#looking' ) ;
                looking.classList.add( 'hidden' ) ;

                var done = document.querySelector( 
                    ( cFilesShown > 0 ) ? '#found' : '#nofile' ) ;
                done.classList.remove( 'hidden' ) ;
            }
        },
        'error': function( err ) {
            handleError( err, cTries, function(){
                odUpdateContent( serviceBase, target, accessToken, tokenType, cTries++ ) ;
            } ) ;
        }
    }) ;
}


window.addEventListener( 'load', function(){
    // Match request (as non-.b)
    var request = window.location.href.match( 
        /^https?:\/\/api.drv.tw\/~([^@]*@[^\/]*)\/([go]d)\/([^\?]*)\?(.*)$/ ) ;
    // Parse hash into params
    var state = '', rest = '#', params = {} ;
    if( '#' == window.location.hash[ 0 ] ) {
        var args = window.location.hash.substring( 1 ).split( '&' ) ;
        for( var i = 0; i < args.length; i++ ) {
            var arg = args[ i ].split( '=' ) ;

            if( 2 == arg.length ) {
                params[ arg[ 0 ] ] = decodeURIComponent( arg[ 1 ] ) ;

                if( 'state' !== arg[ 0 ] )
                    rest += ( 1 == rest.length ? '' : '&' ) + args[ i ] ;
            }
        }
    }

    if( request ) {
        var username = request[ 1 ],
            serviceCode = request[ 2 ],
            uri = request[ 3 ],
            option = request[ 4 ] ;

        if( !params[ 'access_token' ] ) {
            if( 'gd' == serviceCode ) {
                var urlNext = window.location.href.replace( window.location.hash, '' ) ;
                var urlOauth = 'https://accounts.google.com/o/oauth2/v2/auth'
                    + '?scope=https%3A%2F%2Fwww.googleapis.com%2Fauth%2Fdrive.readonly'
                    + '&redirect_uri=https://api.drv.tw/.b/gd/'
                    + '&state=' + encodeURIComponent( urlNext )
                    + '&response_type=token'
                    + '&client_id=377757361231-areciaupege06ftl6ttshr4f93lnssbk.apps.googleusercontent.com'
                    + '&login_hint=' + encodeURIComponent( username ) ;
                window.location.href = urlOauth ;
            }
            else if( 'od' == serviceCode ) {
                var urlNext = window.location.href.replace( window.location.hash, '' ) ;
                var urlOauth = 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize'
                    + '?scope=Files.Read'
                    + '&redirect_uri=https://api.drv.tw/.b/od/'
                    + '&state=' + encodeURIComponent( urlNext )
                    + '&response_type=token'
                    + '&client_id=228a690d-3bab-43cc-9ba2-2b121f20e8d0'
                    + '&login_hint=' + encodeURIComponent( username ) ;
                window.location.href = urlOauth ;
            }
        }
        else {
            // Authentication done. URL should contain ?a=admin. Grab access_token from hash
            window.location.hash = 'authed=1' ; // Hide all info. This shall not re-load browser
            var target = window.location.protocol 
                + '//' + window.location.host + window.location.pathname ;

            window.fetch( target + '?a=siteName' )
                .then( function( response ){
                    return response.json() ;
                })
                .then( function( result ){
                    if( result && result.siteName ) {
                        var serviceBase = result.siteName + '.on.drv.tw' ;

                        if( 'gd' == serviceCode )
                            gdUpdateContent( serviceBase, target,
                                params[ 'access_token' ], params[ 'token_type' ], 0 ) ;
                        else if( 'od' == serviceCode )
                            odUpdateContent( serviceBase, target,
                                params[ 'access_token' ], params[ 'token_type' ], 0 ) ;

                        document.body.classList.remove( 'hidden' ) ;
                    }
                }) ;
        }
    }
    else if( window.location.href.match( /\/\.b\/[go]d\// ) && params[ 'state' ] )
        // Finishing up authentication as /.b/gd/#...
        window.location.href = params[ 'state' ] + rest ;
    else
        window.location.href = 'https://www.drv.tw' ;
}) ;

function hasClass( e, cls ) {
    return ( ' ' + e.className + ' ' ).replace( /[\n\t]/g, ' ' ).indexOf( ' ' + cls + ' ' ) > -1 ;
}

function onReadmore( ev ) {
    var t = ev.target ;
    var m = document.querySelector( '#' + t.getAttribute( 'data-target' ) ) ;
    var bOpen = hasClass( m, 'open' ) ;
    if( bOpen ) {
        t.classList.remove( 'open' ) ;
        m.classList.remove( 'open' ) ;
    }
    else {
        t.classList.add( 'open' ) ;
        m.classList.add( 'open' ) ;
    }
}
var rms = document.querySelectorAll( '.readmore' ) ;
for( var i = 0; i < rms.length; i++ )
    rms[ i ].addEventListener( 'click', onReadmore ) ;

})(window,document,jQuery) ;