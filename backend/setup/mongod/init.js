conn=new Mongo();
db=conn.getDB('admin');
db.createUser(
  {
    user: 'YOUR_ADMIN_USER',
    pwd: passwordPrompt(),
    roles:[{role:'root',db:'admin'}]
  }
);
db=conn.getDB('wwwdrv');
db.createUser(
  {
    user: 'drvuser',
    pwd: passwordPrompt(),
    roles:[{role:'readWrite',db:'wwwdrv'}]
  }
);
